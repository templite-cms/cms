<?php

namespace Templite\Cms\Http\Controllers\Api\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\Controller;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiChatSession;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\Ai\Runs\AiRunDispatcher;
use Templite\Cms\Services\Ai\Runs\RunWatchdog;

/**
 * Диалоги с AI-ассистентом: список, чтение, удаление.
 */
class AiSessionsController extends Controller
{
    public function index(): JsonResponse
    {
        $sessions = AiChatSession::templite()->where('manager_id', $this->managerId())
            ->select(['id', 'title', 'updated_at'])
            ->withCount('messages')
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->get()
            ->map(fn (AiChatSession $s) => [
                'id' => $s->id,
                'title' => $s->title ?: 'Новый диалог',
                'updated_at' => $s->updated_at?->toIso8601String(),
                'messages_count' => $s->messages_count,
                'templite' => true,
            ]);

        return $this->success($sessions)->header('Cache-Control', 'private, no-store');
    }

    /**
     * Сообщения отдаются с конца порциями: длинная переписка иначе приезжала бы
     * целиком, а нужен последний экран. Прокрутка вверх запрашивает предыдущие
     * через before_id. Вместе с сообщениями — статусы их ходов и идущий ход:
     * по нему панель подключается к журналу после перезагрузки.
     */
    public function show(Request $request, int $id, RunWatchdog $watchdog, AiRunDispatcher $dispatcher): JsonResponse
    {
        $session = $this->findOwn($id);

        if (! $session) {
            return $this->error('Диалог не найден.', 404);
        }

        // startNext дешёвый и идемпотентный: заодно поднимает очередь, если
        // процесс упал между созданием хода и его запуском.
        $watchdog->reapSession($session->id);
        $dispatcher->startNext($session->id);

        $limit = min(max((int) $request->input('limit', 30), 1), 100);
        $beforeId = (int) $request->input('before_id');

        $query = $session->messages()->orderByDesc('id')->limit($limit + 1);

        if ($beforeId > 0) {
            $query->where('id', '<', $beforeId);
        }

        // Лишняя запись сверх лимита говорит, что выше есть ещё.
        $rows = $query->get();
        $hasMore = $rows->count() > $limit;
        $messages = $rows->take($limit)->reverse()->values();
        $ids = $messages->pluck('id');

        $runs = AiRun::where('session_id', $session->id)
            ->where(fn ($q) => $q->whereIn('message_id', $ids)->orWhereIn('assistant_message_id', $ids))
            ->get(['id', 'status', 'message_id', 'assistant_message_id', 'connection_id', 'usage', 'context']);

        $runOf = function ($m) use ($runs) {
            $run = $runs->first(fn (AiRun $r) => $m->role === 'user'
                ? $r->message_id === $m->id
                : $r->assistant_message_id === $m->id);

            return $run ? [
                'id' => $run->id, 'status' => $run->status, 'templite' => (bool) $run->connection_id,
                'billing' => $run->connection_id ? $run->usage : null,
                ...(($run->context['profile'] ?? null) === 'site' ? ['site' => true] : []),
                ...(($run->context['profile'] ?? null) === 'image' ? ['image' => true] : []),
            ] : null;
        };

        $active = AiRun::where('session_id', $session->id)->where('status', AiRun::RUNNING)->first();

        $images = $messages->flatMap(fn ($m) => $m->meta['images'] ?? []);
        $reviews = AiChangeSet::whereIn('id', $images->pluck('review_id')->filter())
            ->whereIn('run_id', $runs->pluck('id'))->get(['id', 'status', 'recovery'])->keyBy('id');
        $changeIds = $messages->pluck('meta.proposal.change_set_id')->filter();
        $states = $changeIds->isEmpty() ? collect() : AiChangeSet::whereIn('id', $changeIds)
            ->whereIn('run_id', $runs->pluck('id'))->pluck('status', 'id');

        return $this->success([
            'id' => $session->id,
            'title' => $session->title,
            'templite' => true,
            'has_more' => $hasMore,
            'active_run' => $active?->brief(),
            'messages' => $messages->map(fn ($m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => (string) $m->content,
                'proposal' => $m->meta['proposal'] ?? null,
                'change_status' => $states->get($m->meta['proposal']['change_set_id'] ?? null),
                'tools' => $m->meta['tools'] ?? [],
                'links' => $m->meta['links'] ?? [],
                'images' => collect($m->meta['images'] ?? [])
                    ->whereNotNull('review_id')->values()
                    ->map(function ($img) use ($reviews) {
                        $review = $reviews->get($img['review_id']);
                        $img['pending'] = $review?->status === AiChangeSet::PENDING;
                        $img['rejected'] = ! $review || $review->status === AiChangeSet::DISCARDED;
                        if ($review?->status === AiChangeSet::APPLIED) {
                            $img['file_id'] = $review->recovery['file_id'];
                            $img['url'] = $review->recovery['url'];
                        }

                        return $img;
                    })
                    ->all(),
                // Старые сообщения шагов не имеют — панель покажет их как раньше.
                'steps' => $m->meta['steps'] ?? [],
                'error' => $m->meta['error'] ?? null,
                'truncated' => (bool) ($m->meta['truncated'] ?? false),
                'compacted' => (bool) ($m->meta['compacted'] ?? false),
                'run' => $runOf($m),
            ])->all(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(int $id): JsonResponse
    {
        $session = $this->findOwn($id);

        if (! $session) {
            return $this->error('Диалог не найден.', 404);
        }

        foreach ($session->runs()->whereNotNull('remote_run_id')->pluck('id') as $runId) {
            app(RunGrants::class)->stop(['run_id' => $runId]);
        }
        $session->delete();

        return $this->success(null, 'Диалог удалён.');
    }

    /** Чужие сессии не отдаём: иначе переписку можно вытащить, подставив id. */
    private function findOwn(int $id): ?AiChatSession
    {
        return AiChatSession::templite()->where('manager_id', $this->managerId())->find($id);
    }

    private function managerId(): int
    {
        $user = auth()->user() ?? auth('manager')->user();

        return (int) ($user?->id ?? 0);
    }
}
