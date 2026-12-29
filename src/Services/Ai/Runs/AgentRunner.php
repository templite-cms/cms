<?php

namespace Templite\Cms\Services\Ai\Runs;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Templite\Cms\Exceptions\RunCancelledException;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\BlockCodeVersion;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\ActionChannel;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Changes\CodeChanges;
use Templite\Cms\Services\Ai\Changes\PageBlockDesign;
use Templite\Cms\Services\Ai\Changes\PageBlockRemoval;
use Templite\Cms\Services\Ai\Changes\PageBlockEdits;
use Templite\Cms\Services\Ai\Changes\ActionChanges;
use Templite\Cms\Services\Ai\Changes\IsolatedTools;
use Templite\Cms\Services\Ai\Changes\ImageReviews;
use Templite\Cms\Services\Ai\Changes\SharedChanges;
use Templite\Cms\Services\Ai\Changes\DesignAssets;
use Templite\Cms\Services\Ai\Gateway\DesignCheck;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Ai\Gateway\AssistantProfile;
use Templite\Cms\Services\Ai\Gateway\CoffeeProfile;
use Templite\Cms\Services\Ai\Gateway\CommandJournal;
use Templite\Cms\Services\Ai\Gateway\GatewayRun;
use Templite\Cms\Services\Ai\Tools\ToolRegistry;

/**
 * Исполнитель хода агента. Работает вне HTTP-ответа (очередь или после
 * отправки ответа), поэтому всё, что видит пользователь, уходит в журнал
 * событий, а не в поток.
 */
class AgentRunner
{
    /** Как часто обновлять heartbeat и проверять отмену, секунд. */
    private const TICK_INTERVAL = 3.0;

    private float $lastTick = 0.0;

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly EditorOpStore $editorOps,
        private readonly RunFinalizer $finalizer,
        private readonly AiRunDispatcher $dispatcher,
    ) {}

    public function run(AiRun $run): void
    {
        // Забираем ход атомарно: повторная выдача задания очередью (retry_after)
        // не должна запустить тот же ход второй раз.
        $claimed = AiRun::whereKey($run->id)
            ->where('status', AiRun::RUNNING)
            ->whereNull('started_at')
            ->update(['started_at' => now(), 'heartbeat_at' => now()]);

        if (! $claimed) {
            return;
        }

        $run->refresh();
        $sink = new DbEventSink($run->id);
        $this->lastTick = microtime(true);
        $previousGuard = Auth::getDefaultDriver();
        // Берём из контейнера на каждый ход, а не в конструкторе: раннер живёт
        // дольше задания, а ActionChannel — scoped и между заданиями пересоздаётся
        $channel = app(ActionChannel::class);
        $channel->enter(ActionChannel::ASSISTANT, $run->id);

        try {
            $this->execute($run, $sink);
            $sink->flush();
            $this->close($run, AiRun::COMPLETED);
        } catch (RunCancelledException) {
            // Ход мог закрыть сторож — после его done в журнал не пишем.
            if (AiRun::whereKey($run->id)->whereIn('status', AiRun::ACTIVE)->exists()) {
                $sink->flush();
            }

            $this->close($run, AiRun::CANCELLED, ['code' => 'cancelled', 'message' => 'Остановлено.']);
        } catch (ConnectionError $e) {
            $sink->flush();
            $cancelled = $run->fresh()?->cancel_requested_at !== null;
            $message = $e->getMessage();
            if (($run->context['profile'] ?? null) === 'image' && $e->reason === 'UNSAFE_OUTPUT'
                && ($run->usage['charged_mu'] ?? null) === 0 && ! $run->usage['pending']) {
                $message = 'Картинка не прошла проверку. За неё ничего не списано. Можно запросить новую оценку выше в чате.';
            }
            $this->close($run, $cancelled ? AiRun::CANCELLED : AiRun::FAILED, ['code' => $e->reason, 'message' => $message]);
        } catch (\Throwable $e) {
            report($e);

            try {
                $sink->flush();
            } catch (\Throwable) {
                // Журнал недоступен — закрываем ход тем, что успело записаться.
            }

            // Текст исключения пользователю не показываем: у QueryException в нём
            // SQL с данными. Подробности — в report() выше.
            $this->close($run, AiRun::FAILED, ['code' => 'internal_error', 'message' => 'Внутренняя ошибка ассистента — подробности в журнале сервера.']);
        } finally {
            $channel->leave();
            // Следующее задание в этом воркере может принадлежать другому менеджеру.
            Auth::guard('manager')->forgetUser();
            Auth::shouldUse($previousGuard);
        }

        // Очередь сообщений диалога: следующий ход стартует сам. Сбой запуска
        // не должен ронять задание текущего хода — он уже закрыт.
        try {
            $this->dispatcher->startNext($run->session_id);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Закрыть ход. Сбой закрытия не должен ронять воркер: ход дочистит сторож,
     * а очередь диалога всё равно надо двигать дальше.
     *
     * @param  array{code:string,message:string}|null  $error
     */
    private function close(AiRun $run, string $status, ?array $error = null): void
    {
        try {
            $this->finalizer->finalize($run, $status, $error);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function execute(AiRun $run, EventSink $sink): void
    {
        // До обновления в очереди могли остаться задания без разрешения Templite AI.
        if (! $run->connection_id || ! $run->remote_run_id) {
            throw new ConnectionError('NEW_CHAT');
        }

        $profile = $run->context['profile'] ?? null;
        if ($profile === 'site' || ($profile === 'assistant' && ($run->context['site_outline'] ?? false))) {
            $this->actAs($run);
            app(GatewayRun::class)->site($run, $sink, fn (int $delay) => $this->sleep($delay, $run, $sink));
        } elseif ($profile === 'assistant') {
            $this->actAs($run);
            $this->conversation($run, $sink);
        } elseif ($profile === 'image') {
            app(GatewayRun::class)->image($run, $sink);
        } elseif ($profile === CoffeeProfile::SLUG) {
            app(GatewayRun::class)->execute($run, $sink);
        } else {
            throw new ConnectionError('UNSUPPORTED_VERSION');
        }
    }

    private function conversation(AiRun $run, EventSink $sink): void
    {
        $profile = app(AssistantProfile::class);
        $gateway = app(GatewayRun::class);
        $history = $profile->history($run);
        $turn = [];
        $editor = $run->context['editor'];
        $draft = isset($run->context['draft'])
            ? json_decode(Crypt::decryptString($run->context['draft']), true, flags: JSON_THROW_ON_ERROR)
            : [];
        $ctx = EditorContext::fromRequest($editor + $draft);

        $sequence = 0;
        $step = 1;
        $repair = false;
        $waits = 0;
        while (true) {
            $this->tick($run, $sink, force: true);
            try {
                $result = $gateway->chat($run, $sink, $history, $turn, $step, $repair);
            } catch (ConnectionError $e) {
                if ($e->reason === 'INVALID_TOOL_ARGUMENTS' && ! $repair) {
                    // Предыдущая попытка закрыта без команд и списания. Исправление — новый шаг.
                    $repair = true;
                    $step++;

                    continue;
                }
                if ($e->retryAfter === null) {
                    throw $e;
                }
                // Шлюз отклонил запрос до допуска. Сохраняем ID шага и запроса.
                $sink->emit('retrying', [
                    'attempt' => ++$waits, 'delay' => $e->retryAfter, 'reset_step' => false,
                    'message' => 'Ожидаю следующего вызова модели.',
                ]);
                $this->sleep($e->retryAfter, $run, $sink);

                continue;
            }
            $repair = false;
            $waits = 0;
            $step++;
            $this->tick($run, $sink, force: true);
            if ($result->toolCalls === []) {
                $this->finishStep($result, $sink);

                return;
            }

            $first = $result->toolCalls[0];
            if ($first['function']['name'] === AssistantCatalog::REMOVE) {
                $outcome = app(CommandJournal::class)->assistant($run, ++$sequence, $first, function () use ($profile, $first, $ctx, $run, $sink) {
                    app(RunGrants::class)->forAction($run->id, $profile->canAccess(...));
                    $args = json_decode($first['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);
                    $op = app(PageBlockRemoval::class)->operation($run, $ctx, $args);
                    if (! $op) {
                        return ['count' => 0];
                    }
                    $event = $this->editorOp(['status' => 'proposed_to_editor', 'editor_op' => $op], $ctx, $run);
                    $sink->emit('editor_op', $event);

                    return ['op_id' => $event['op_id'], 'count' => count($op['payload']['page_block_ids'])];
                });
                $sink->emit('delta', ['text' => $outcome['count']
                    ? 'Передал в редактор удаление блоков ('.$outcome['count'].'). До сохранения страницы правку можно отменить.'
                    : 'На странице нет блоков, которые нужно удалить.']);
                $sink->emit('step_end', ['has_tools' => false]);

                return;
            }

            if ($first['function']['name'] === AssistantCatalog::DESIGN) {
                [$first, $summary] = app(DesignCheck::class)->inspect($run, $sink, end($history), $first, $step);
                $this->tick($run, $sink, force: true);
                app(CommandJournal::class)->assistant($run, ++$sequence, $first, function () use ($profile, $first, $ctx, $run, $sink) {
                    $manager = app(RunGrants::class)->forAction($run->id, $profile->canAccess(...));
                    Auth::guard('manager')->setUser($manager);
                    $args = json_decode($first['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);
                    $op = app(PageBlockDesign::class)->operation($manager, $run, $args);
                    $event = $this->editorOp(['status' => 'proposed_to_editor', 'editor_op' => $op], $ctx, $run);
                    $sink->emit('editor_op', $event);

                    return ['op_id' => $event['op_id']];
                });
                $sink->emit('delta', ['text' => trim($summary.' Передал новое оформление блока в редактор страницы.')]);
                $sink->emit('step_end', ['has_tools' => false]);

                return;
            }

            $image = $first['function']['name'] === 'generate_image';
            if ($image || in_array($first['function']['name'], AssistantCatalog::REVIEW, true)) {
                app(CommandJournal::class)->assistant($run, ++$sequence, $first, function () use ($profile, $first, $run, $sink) {
                    $manager = app(RunGrants::class)->forAction($run->id, $profile->canAccess(...));
                    $handler = $first['function']['name'] === 'generate_image' ? ImageReviews::class : SharedChanges::class;
                    $proposal = app($handler)->record($manager, $run, $first);
                    $sink->emit('proposal', $proposal);

                    return $proposal;
                });
                $sink->emit('delta', ['text' => $image ? 'Проверьте описание и стоимость генерации.' : 'Подготовил изменение общих данных. Проверьте его перед сохранением.']);
                $sink->emit('step_end', ['has_tools' => false]);

                return;
            }

            // Shared code outside the page editor still goes through review.
            if (isset(AssistantCatalog::PROPOSALS[$first['function']['name']])) {
                app(CommandJournal::class)->assistant($run, ++$sequence, $first, function () use ($profile, $first, $run, $sink) {
                    $manager = app(RunGrants::class)->forAction($run->id, $profile->canAccess(...));
                    $proposal = app(CodeChanges::class)->record($manager, $run, $first);
                    $sink->emit('proposal', $proposal);

                    return $proposal;
                });
                $sink->emit('delta', ['text' => 'Подготовил изменения кода. Проверьте их перед применением.']);
                $sink->emit('step_end', ['has_tools' => false]);

                return;
            }

            foreach ($result->toolCalls as $call) {
                $this->tick($run, $sink, force: true);
                $turn[] = app(CommandJournal::class)->assistant($run, ++$sequence, $call, function () use ($profile, $call, $ctx, $run, $sink) {
                    $manager = app(RunGrants::class)->forAction($run->id, $profile->canAccess(...));
                    Auth::guard('manager')->setUser($manager);
                    $name = $call['function']['name'];
                    $args = json_decode($call['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);
                    if (in_array($name, [...AssistantCatalog::PREVIEW, 'test_action'], true)) {
                        $sink->emit('tool_call', ['name' => $name, 'args' => []]);
                        $isolation = app(IsolatedTools::class);
                        $data = $name === 'test_action' ? $isolation->testAction($args, $ctx) : $isolation->preview($manager, $name, $args, $ctx);
                        $sink->emit('tool_result', ['name' => $name, 'summary' => isset($data['error']) ? 'Проверка не прошла' : 'Проверено в изоляции']);

                        return $profile->feedback($call, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                    }
                    if ($name === 'list_block_versions') {
                        $versions = BlockCodeVersion::where('block_id', $args['block_id'])->latest('id')
                            ->offset($args['offset'] ?? 0)->limit(min($args['limit'] ?? 10, 30))
                            ->get(['id', 'created_at', 'source']);

                        return $profile->feedback($call, json_encode(['versions' => $versions], JSON_THROW_ON_ERROR));
                    }
                    if ($name === AssistantCatalog::GROUP) {
                        $names = array_values(array_intersect(AssistantCatalog::GROUPS[$args['group']], $run->context['tools']));

                        return $profile->feedback($call, json_encode(['available' => $names], JSON_THROW_ON_ERROR));
                    }
                    if (in_array($name, AssistantCatalog::EDITOR, true)) {
                        $sink->emit('tool_call', ['name' => $name, 'args' => []]);
                        $data = app(PageBlockEdits::class)->propose($run, $ctx, $name, $args);
                        if (isset($data['editor_op'])) {
                            $sink->emit('editor_op', $this->editorOp($data, $ctx, $run));
                        }
                        $sink->emit('tool_result', ['name' => $name, 'summary' => $this->summarize($data)]);

                        return $profile->feedback($call, json_encode($data, JSON_THROW_ON_ERROR));
                    }
                    if ($name === AssistantCatalog::PHOTOS) {
                        $sink->emit('tool_call', ['name' => $name, 'args' => []]);
                        $assets = app(DesignAssets::class)->search($run, $args);
                        $sink->emit('tool_result', ['name' => $name, 'summary' => ($assets['available'] ?? false)
                            ? 'Подобраны фотографии' : 'Доступен локальный каталог']);

                        return $profile->feedback($call, json_encode($assets, JSON_THROW_ON_ERROR));
                    }
                    $profile->checkWrite($name, $args, $run->context['editor']);
                    $target = $ctx?->page || in_array($name, ['get_action_code', 'get_block_code', 'get_template_code', 'get_global_value', 'list_global_fields', 'add_block_to_page', 'update_block_data', 'apply_preset_to_block', 'update_page'], true) ? $ctx : null;

                    $tool = $this->callTool($call, 'tool_calls', $target, $run, $sink);

                    if ($name === 'get_page' && ($run->context['editor']['page_id'] ?? null) === $args['page_id']) {
                        $data = json_decode($tool['content'], true);
                        if (is_array($data) && ! isset($data['error'])) {
                            if (in_array(AssistantCatalog::DESIGN, $run->context['tools'], true)) {
                                $data['design'] = app(DesignAssets::class)->context($args['page_id']);
                            }
                            if (! isset($args['page_block_id'])) {
                                foreach ($data['blocks'] ?? [] as $index => $block) {
                                    $data['blocks'][$index]['original_position'] = ($args['offset'] ?? 0) + $index + 1;
                                }
                            }
                            $tool['content'] = json_encode($data, JSON_THROW_ON_ERROR);
                        }
                    }

                    return $profile->feedback($call, $tool['content']);
                });
                if (count($turn) > 39) {
                    array_shift($turn);
                }
            }
            $sink->emit('step_end', ['has_tools' => true]);
        }
    }

    private function finishStep(StepResult $result, EventSink $sink): void
    {
        if ($result->finishReason === 'length') {
            $sink->emit('truncated', []);
        }
        $sink->emit('step_end', ['has_tools' => false]);
    }

    /**
     * Инструменты проверяют права через auth() и зовут контроллеры от имени
     * пользователя. В очереди запроса нет — входим под автором хода.
     */
    private function actAs(AiRun $run): void
    {
        $manager = Manager::find($run->manager_id);

        if (! $manager) {
            throw new \RuntimeException('Автор хода удалён.');
        }

        Auth::shouldUse('manager');
        Auth::guard('manager')->setUser($manager);
    }

    private function sleep(int $seconds, AiRun $run, EventSink $sink): void
    {
        $until = microtime(true) + $seconds;

        while (microtime(true) < $until) {
            $this->tick($run, $sink);
            usleep(500_000);
        }
    }

    /**
     * Признак жизни для сторожа и проверка отмены. Без force срабатывает не чаще TICK_INTERVAL.
     *
     * @throws RunCancelledException
     */
    private function tick(AiRun $run, EventSink $sink, bool $force = false): void
    {
        $now = microtime(true);

        if (! $force && $now - $this->lastTick < self::TICK_INTERVAL) {
            return;
        }

        $this->lastTick = $now;

        $state = AiRun::whereKey($run->id)->first(['id', 'status', 'cancel_requested_at']);

        // Диалог удалили вместе с ходом или ход закрыли снаружи — работать не для кого.
        // Проверка до записи: в закрытый ход журнал больше не пишем.
        if (! $state || ! $state->isActive() || $state->cancel_requested_at) {
            throw new RunCancelledException;
        }

        $sink->flush();
        AiRun::whereKey($run->id)->update(['heartbeat_at' => now()]);
    }

    /**
     * @param  array<string,mixed>  $call
     * @return array<string,mixed> сообщение role=tool для модели
     */
    private function callTool(array $call, ?string $finishReason, ?EditorContext $ctx, AiRun $run, EventSink $sink): array
    {
        $name = (string) ($call['function']['name'] ?? '');
        $args = json_decode(($call['function']['arguments'] ?? '') ?: '{}', true);

        $sink->emit('tool_call', ['name' => $name, 'args' => ToolLog::compactArgs(is_array($args) ? $args : [])]);

        if (! is_array($args)) {
            // Битые аргументы нельзя подменять пустыми: инструмент выполнился
            // бы с дефолтами и сделал не то, что просила модель.
            $result = $finishReason === 'length'
                ? ['error' => 'arguments_truncated', 'message' => 'Аргументы вызова обрезаны лимитом длины ответа — разбей правку на несколько вызовов поменьше.']
                : ['error' => 'invalid_arguments', 'message' => 'Аргументы вызова — невалидный JSON. Повтори вызов с корректными аргументами.'];
        } else {
            if ($name === 'validate_action_code' && ($run->context['profile'] ?? null) === 'assistant' && is_string($args['code'] ?? null)) {
                $args['code'] = ActionChanges::document($args['code']);
            }
            $result = $this->tools->execute($name, $args, $ctx);
        }

        $sink->emit('tool_result', ['name' => $name, 'summary' => $this->summarize($result)]);

        // Только массивы: мусор от инструмента редактор всё равно не применит.
        if (is_array($result['editor_op'] ?? null)) {
            $sink->emit('editor_op', $this->editorOp($result, $ctx, $run));
        }

        // Инструмент отдаёт либо карточку страницы (page_id, title, url), либо,
        // как раньше, флаг + отдельный url.
        $navigate = $result['navigate'] ?? null;

        if (is_array($navigate) && ! empty($navigate['url'])) {
            $sink->emit('navigate', $navigate);
        } elseif ($navigate && isset($result['url'])) {
            $sink->emit('navigate', ['url' => $result['url']]);
        }

        return [
            'role' => 'tool',
            'tool_call_id' => $call['id'] ?? $name,
            'content' => $this->tools->encodeResult($name, $result),
        ];
    }

    /**
     * Правку, которую редактор должен применить сам, запоминаем: вкладку могли
     * закрыть или перезагрузить — тогда её применят при следующем открытии.
     *
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    private function editorOp(array $result, ?EditorContext $ctx, AiRun $run): array
    {
        $op = $result['editor_op'];

        if (($result['status'] ?? null) !== 'proposed_to_editor') {
            return $op;
        }

        $record = $this->editorOps->record($run, $ctx, $op);

        return $record
            ? $op + ['op_id' => $record->id, 'target' => ['type' => $record->target_type, 'id' => $record->target_id]]
            : $op;
    }

    /** @param array<string,mixed> $result */
    private function summarize(array $result): string
    {
        if (isset($result['error'])) {
            $message = is_string($result['message'] ?? null) ? ': '.mb_substr($result['message'], 0, 120) : '';

            return 'ошибка '.$result['error'].$message;
        }

        if (($result['status'] ?? null) === 'proposed_to_editor') {
            return 'предложено в редактор';
        }

        return 'ок';
    }
}
