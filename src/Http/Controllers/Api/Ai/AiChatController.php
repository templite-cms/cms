<?php

namespace Templite\Cms\Http\Controllers\Api\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Templite\Cms\Http\Controllers\Api\Controller;
use Templite\Cms\Models\AiChatSession;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Services\Ai\AiSettingsService;
use Templite\Cms\Services\Ai\Changes\ImageReviews;
use Templite\Cms\Services\Ai\Connections\Payers;
use Templite\Cms\Services\Ai\Gateway\GatewayChat;
use Templite\Cms\Services\Ai\Runs\RunJanitor;
use Templite\Cms\Services\Ai\Runs\RunWatchdog;
use Templite\Cms\Services\Ai\Sites\SitePlans;
use Templite\Cms\Services\Ai\Sites\SiteStarts;

/**
 * Отправка сообщения ассистенту. Ответ не ждёт работы агента: создаёт ход
 * и сразу возвращает его id, события хода браузер читает из
 * GET /ai/runs/{id}/events.
 */
class AiChatController extends Controller
{
    public function project(Request $request, Payers $payers, AiSettingsService $settings): JsonResponse
    {
        $manager = $request->user();
        abort_unless($settings->isEnabled() && $manager->hasPermission('pages.view') && $manager->hasPermission('pages.edit'), 403);
        $rules = [
            'connection_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'task' => ['required', 'string', 'in:site,page'],
            'pages' => ['required', 'integer:strict', 'between:1,100'],
            'blocks' => ['required', 'integer:strict', 'between:0,1000'],
            'images' => ['required', 'integer:strict', 'between:0,100'],
            'context_chars' => ['required', 'integer:strict', 'between:0,65536'],
            'new_code' => ['required', 'boolean:strict'],
        ];
        $this->checkGatewayInput($request, array_keys($rules));
        $parameters = $request->validate($rules);
        $outline = $parameters['task'] === 'site' && $parameters['blocks'] === 0;
        abort_if($parameters['task'] === 'page' && $parameters['pages'] !== 1, 422);
        abort_if($outline ? ($parameters['new_code'] || $parameters['images'] > 0) : $parameters['blocks'] < $parameters['pages'], 422);
        $payer = $parameters['connection_id'];
        unset($parameters['connection_id']);

        return $this->success($payers->project($manager, $payer, $parameters));
    }

    public function site(Request $request, int $id, SitePlans $plans): JsonResponse
    {
        $author = $request->user();
        $set = $plans->own($author, $id);
        app(RunWatchdog::class)->reapSession($set->run->session_id);
        $plans->reconcile($author, $set);

        return $this->success($plans->review($author, $set))->header('Cache-Control', 'private, no-store');
    }

    public function siteEstimate(Request $request, int $id, SiteStarts $starts): JsonResponse
    {
        $this->checkGatewayInput($request, ['version']);
        $data = $request->validate(['version' => ['required', 'string', 'size:64']]);

        return $this->success($starts->estimate($request, $id, $data['version']));
    }

    public function siteStart(Request $request, int $id, SiteStarts $starts): JsonResponse
    {
        $identifier = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'];
        $rules = [
            'connection_id' => $identifier, 'estimate_id' => $identifier, 'request_id' => $identifier,
            'confirmed' => ['required', 'accepted'], 'version' => ['required', 'string', 'size:64'],
            'max_mu' => ['required', 'integer:strict', 'min:1'], 'through' => ['required', 'integer:strict', 'between:1,8'],
        ];
        $this->checkGatewayInput($request, array_keys($rules));
        $run = $starts->start($request, $id, $request->validate($rules));

        return $this->turnResponse($run->session, $run);
    }

    public function siteDecision(Request $request, int $id, SitePlans $plans): JsonResponse
    {
        $this->checkGatewayInput($request, ['version', 'decision', 'confirmed']);
        $data = $request->validate([
            'version' => ['required', 'string', 'size:64'], 'decision' => ['required', 'in:publish,cancel,undo'],
            'confirmed' => ['required', 'accepted'],
        ]);

        return $this->success($plans->decide($request->user(), $id, $data['version'], $data['decision']));
    }

    public function imageEstimate(Request $request, int $id, GatewayChat $chat): JsonResponse
    {
        $this->checkGatewayInput($request, []);

        return $this->success($chat->imageEstimate($request, $id));
    }

    public function image(Request $request, int $id, GatewayChat $chat): JsonResponse
    {
        $this->checkGatewayInput($request, ['connection_id', 'estimate_id', 'request_id', 'max_mu', 'confirmed']);
        $identifier = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'];
        $input = $request->validate([
            'connection_id' => $identifier, 'estimate_id' => $identifier, 'request_id' => $identifier,
            'max_mu' => ['required', 'integer:strict', 'min:1'], 'confirmed' => ['required', 'accepted'],
        ]);
        $run = $chat->image($request, $id, $input);

        return $this->turnResponse($run->session, $run);
    }

    public function previewImage(Request $request, int $id, ImageReviews $reviews): Response
    {
        return response($reviews->preview($request->user(), $id), 200, [
            'Cache-Control' => 'private, no-store', 'Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public function decideImage(Request $request, int $id, ImageReviews $reviews): JsonResponse
    {
        $this->checkGatewayInput($request, ['accept']);
        $input = $request->validate(['accept' => ['required', 'boolean:strict']]);

        return $this->success($reviews->decide($request->user(), $id, $input['accept']));
    }

    public function estimate(Request $request, GatewayChat $chat): JsonResponse
    {
        $this->checkGatewayInput($request, ['connection_id', 'page_id']);
        $input = $request->validate([
            'connection_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'page_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->success($chat->estimate($request, $input['connection_id'], (int) $input['page_id']));
    }

    public function message(Request $request, GatewayChat $chat): JsonResponse
    {
        $id = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'];
        $rules = [
            'connection_id' => $id,
            'request_id' => $id,
            'message' => ['required', 'string', 'max:4000'],
            'session_id' => ['nullable', 'integer:strict', 'min:1'],
            'editor' => ['present', 'array:page_id,block_id,template_id,action_id', 'max:1'],
            'draft' => ['sometimes', 'array:page,blocks,kind,code,screen,values,stamp'],
        ];
        $this->checkGatewayInput($request, array_keys($rules));
        abort_if(strlen($request->getContent()) > 262144, 413);
        $input = $request->validate($rules + [
            'editor.*' => ['integer:strict', 'min:1'],
            'draft.page' => ['sometimes', 'array:id,title,url,alias,status,template_id,img,seo_data,social_data'],
            'draft.page.id' => ['required_with:draft.page', 'integer:strict', 'same:editor.page_id'],
            'draft.stamp' => ['sometimes', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'draft.kind' => ['sometimes','in:block,template,action,settings'],
            'draft.code' => ['sometimes','array:php,template,style,script'],
            'draft.code.*' => ['nullable','string','max:120000'],
            'draft.screen' => ['sometimes','in:structure,values'],
            'draft.values' => ['sometimes','array'],
            'draft.blocks' => ['sometimes', 'array', 'list', 'max:250'],
            'draft.blocks.*' => ['array:page_block_id,block_id,block_slug,order,status,data,linked_preset,cache_enabled,has_actions'],
        ]);
        if (isset($input['draft'])) {
            $draft = $input['draft'];
            $kind = $draft['kind'] ?? 'page';
            $keys = match ($kind) {
                'page' => ['page','blocks'], 'settings' => ['kind','screen','values'], default => ['kind','code'],
            };
            if ($kind !== 'page' && isset($draft['stamp'])) {
                $keys[]='stamp';
            }
            abort_unless(count($keys) === count($draft) && ! array_diff($keys, array_keys($draft)), 422);
            if ($kind === 'settings') {
                abort_unless(! $input['editor'] && $request->user()->hasPermission('settings.view'), 403);
            } else {
                abort_unless(isset($input['editor'][$kind.'_id']), 422);
                if ($kind !== 'page') {
                    abort_unless($request->user()->hasPermission($kind.'s.code'), 403);
                    $parts = $kind === 'action' ? ['php'] : ['template','style','script'];
                    abort_if(array_diff(array_keys($draft['code']),$parts) || ! $draft['code'], 422);
                } else {
                    abort_unless(isset($draft['page']['id']), 422);
                }
            }
        }
        $run = $chat->message($request, $input);

        return $this->turnResponse($run->session, $run);
    }

    public function generate(Request $request, GatewayChat $chat): JsonResponse
    {
        $this->checkGatewayInput($request, [
            'connection_id', 'estimate_id', 'request_id', 'page_id', 'session_id', 'max_mu', 'confirmed',
        ]);
        $id = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'];
        $input = $request->validate([
            'connection_id' => $id,
            'estimate_id' => $id,
            'request_id' => $id,
            'page_id' => ['required', 'integer', 'min:1'],
            'session_id' => ['nullable', 'integer', 'min:1'],
            'max_mu' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $run = $chat->start($request, $input);

        return $this->turnResponse($run->session, $run);
    }

    private function checkGatewayInput(Request $request, array $fields): void
    {
        abort_unless($request->isJson() && ! $request->query->count(), 400);
        abort_if(array_diff(array_keys($request->json()->all()), $fields), 422);
    }

    private function turnResponse(AiChatSession $session, AiRun $run): JsonResponse
    {
        if (random_int(1, 50) === 1) {
            app(RunJanitor::class)->prune();
        }

        return $this->success([
            'session' => [
                'id' => $session->id,
                'title' => $session->title,
            ],
            'run' => $run->brief(),
            'user_message_id' => $run->message_id,
            'assistant_message_id' => $run->assistant_message_id,
        ]);
    }
}
