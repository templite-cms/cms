<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Services\Ai\Changes\ImageReviews;
use Templite\Cms\Services\Ai\Changes\PageChanges;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\Ai\Runs\EventSink;
use Templite\Cms\Services\Ai\Runs\StepResult;
use Templite\Cms\Services\Ai\Sites\SiteBrief;
use Templite\Cms\Services\Ai\Sites\SitePlans;

final readonly class GatewayRun
{
    public function __construct(
        private GatewayTransport $transport,
        private CoffeeProfile $profile,
        private AssistantProfile $assistant,
        private CommandJournal $journal,
        private GatewayActions $actions,
        private PageChanges $changes,
        private RunGrants $grants,
        private AccountApi $api,
        private BudgetDrafts $drafts,
    ) {}

    public function site(AiRun $run, EventSink $sink, callable $pause): void
    {
        $plans = app(SitePlans::class);
        $outline = $run->context['site_outline'] ?? false;
        $canAccess = $outline ? $this->assistant->canAccess(...) : $plans->canAccess(...);
        if ($outline) {
            $prompt = SiteBrief::outline($run->session->messages()->findOrFail($run->message_id)->content);
            $index = 0;
        } else {
            $author = $this->grants->forAction($run->id, $canAccess);
            $site = $plans->own($author, $run->context['site_id']);
            $index = count($site->changes['results']);
            $sink->emit('proposal', ['kind' => 'site', 'change_set_id' => $site->id, 'building' => true]);
        }
        while ($index < ($run->context['through'] ?? 1)) {
            $token = $this->grants->forStep($run->id, $canAccess);
            if (! $outline) {
                $site->refresh();
                $current = $plans->review($author, $site);
                if ($current['done'] !== $index || $current['conflict']) {
                    throw new ConnectionError('PAGE_CHANGED');
                }
                $prompt = SiteBrief::page($site->base, $index);
            }
            $id = 's'.($index + 1);
            $body = [
                'step_id' => $id, 'catalog_version' => 'cms-2', 'profile' => 'assistant', 'kind' => 'chat',
                'editor' => (object) [], 'tools' => [], 'messages' => [['role' => 'user', 'text' => $prompt]],
            ];
            app(GatewayContext::class)->check($body);
            $body['request_id'] = hash('sha256', $run->remote_run_id.'/'.$id);
            $before = $run->usage['charged_mu'] ?? 0;
            try {
                $result = $this->charge($run, $sink, $token, fn () => $this->transport->request($token, $run->remote_run_id, $body));
            } catch (ConnectionError $e) {
                if ($e->retryAfter === null) {
                    throw $e;
                }
                $pause($e->retryAfter);

                continue;
            }
            if (($result->type ?? null) !== 'text' || ($result->finish_reason ?? null) !== 'stop' || ! is_string($result->text ?? null)) {
                throw new ConnectionError('INVALID_MODEL_RESPONSE');
            }
            DB::transaction(function () use ($plans, $run, $canAccess, $result, $index, $before, $outline, $sink) {
                AiRun::lockForUpdate()->findOrFail($run->id);
                $manager = $this->grants->forAction($run->id, $canAccess);
                if ($outline) {
                    $set = $plans->propose($manager, $run, SiteBrief::plan($result->text));
                    $sink->emit('proposal', ['kind' => 'site', 'change_set_id' => $set->id]);
                    $text = 'Проверьте карту сайта, общее меню и бюджет. Страницы ещё не созданы.';
                } else {
                    $plans->savePage($manager, $run, $index, SiteBrief::copy($result->text), $run->usage['charged_mu'] - $before);
                    $text = 'Готов черновик №'.($index + 1).".\n";
                }
                $sink->emit('delta', ['text' => $text]);
                $sink->emit('step_end', ['has_tools' => false]);
            });
            $index++;
        }
    }

    public function image(AiRun $run, EventSink $sink): void
    {
        $reviews = app(ImageReviews::class);
        $token = $this->grants->forStep($run->id, $reviews->canAccess(...));
        $prompt = $reviews->description($run)['prompt'];
        app(GatewayContext::class)->check($prompt);
        $body = [
            'request_id' => hash('sha256', $run->remote_run_id.'/image'), 'step_id' => 'image',
            'kind' => 'image', 'profile' => 'image', 'catalog_version' => 'cms-2',
            'editor' => (object) [], 'tools' => [], 'messages' => [['role' => 'user', 'text' => $prompt]],
        ];
        $result = $this->charge($run, $sink, $token, fn () => $this->transport->request($token, $run->remote_run_id, $body));
        DB::transaction(function () use ($reviews, $result, $run, $sink) {
            AiRun::lockForUpdate()->findOrFail($run->id);
            $this->grants->forAction($run->id, $reviews->canAccess(...));
            $sink->emit('image_review', $reviews->store($run, $result->b64_json));
            $sink->emit('delta', ['text' => 'Картинка готова. Примите её, чтобы сохранить в медиатеку.']);
            $sink->emit('step_end', ['has_tools' => false]);
        });
    }

    public function execute(AiRun $run, EventSink $sink): void
    {
        $reading = $this->step($run, $sink);
        $this->step($run, $sink, $reading);
    }

    private function step(AiRun $run, EventSink $sink, ?array $reading = null): array
    {
        $token = $this->grants->forStep($run->id, $this->profile->canAccess(...));
        $prior = $reading['command_id'] ?? null;
        $completed = $this->journal->completed($run, $prior);
        if ($completed !== null) {
            $run->refresh();

            return $completed;
        }
        $command = $this->charge($run, $sink, $token, fn () => $this->transport->step($token, $run->remote_run_id, $run->context, $reading));

        return $this->applyCoffee($run, $sink, $command, $prior);
    }

    public function chat(AiRun $run, EventSink $sink, array $history, array $turn, int $step, bool $repair, bool $internal = false): StepResult
    {
        $token = $this->grants->forStep($run->id, $this->assistant->canAccess(...));
        $body = $this->assistant->body($run, $history, $turn, $step, $repair);
        $command = $this->charge($run, $sink, $token, fn () => $this->transport->request($token, $run->remote_run_id, $body));
        $this->grants->forAction($run->id, $this->assistant->canAccess(...));

        if (($command->type ?? null) === 'text' && count((array) $command) === 3
            && is_string($command->text ?? null) && trim($command->text) !== ''
            && in_array($command->finish_reason ?? null, ['stop', 'length'], true)) {
            if (! $internal) {
                $sink->emit('delta', ['text' => $command->text]);
            }

            return new StepResult($command->text, [], $command->finish_reason, null);
        }

        return new StepResult('', $this->assistant->calls($command, $body['tools']), 'tool_calls', null);
    }

    private function charge(AiRun $run, EventSink $sink, #[\SensitiveParameter] string $token, callable $send): \stdClass
    {
        $tracked = isset($run->context['site_id']);
        if ($tracked) {
            // A worker lost during the paid call must not reopen the unconfirmed balance.
            $this->usage($run, $sink, $run->usage['charged_mu'] ?? 0, true);
        }
        $run->forceFill(['heartbeat_at' => now()])->saveQuietly();
        try {
            $result = $send();
            $charged = ($run->usage['charged_mu'] ?? 0) + $result['charged_mu'];
            $maximum = $run->context['max_mu'] ?? null;
            if ($maximum === null ? $result['free_mu'] !== 0 : $charged + $result['free_mu'] !== $maximum) {
                throw new ConnectionError('OUTCOME_UNKNOWN');
            }
        } catch (ConnectionError $e) {
            if ($e->retryAfter !== null) {
                if ($tracked) {
                    $this->usage($run, $sink, $run->usage['charged_mu'] ?? 0, false);
                }
                throw $e;
            }
            try {
                $state = $this->api->runStatus($run->remote_run_id, $token);
                $this->usage($run, $sink, $state['charged_mu'], $state['held_mu'] > 0);
            } catch (ConnectionError) {
                $this->usage($run, $sink, $run->usage['charged_mu'] ?? 0, true);
            }
            if ($e->reason === 'BUDGET_EXCEEDED' && $run->context['profile'] === CoffeeProfile::SLUG) {
                $this->drafts->save($run->manager_id, $run->connection_id, 'block', ['page_id' => $run->context['page_id']]);
            }
            throw $e;
        }

        // Известный расход сохраняется и при потере прав или конфликте локальной версии.
        $this->usage($run, $sink, $charged, false);

        return $result['command'];
    }

    private function applyCoffee(AiRun $run, EventSink $sink, \stdClass $command, ?string $prior): array
    {
        return $this->journal->once($run, $command, $prior, function (AiRun $locked, array $arguments) use ($command, $sink): array {
            $action = $this->actions->execute($locked, $command, $arguments);
            if ($command->name === GatewayCatalog::READ) {
                $sink->emit('tool_call', ['name' => GatewayCatalog::READ]);
                $sink->emit('tool_result', ['summary' => CoffeeProfile::SLUG]);
                $sink->emit('step_end', ['has_tools' => true]);
            } else {
                $action['change_set_id'] = $this->changes->record($locked, $action)->id;
                $sink->emit('proposal', $action);
                $sink->emit('delta', ['text' => "Предлагаю заголовок для первого экрана\n\n**".$action['data']['text']."**\n\nСтраница не изменена."]);
                $sink->emit('step_end', ['has_tools' => false]);
            }
            $sink->flush();

            return $action;
        });
    }

    private function usage(AiRun $run, EventSink $sink, int $charged, bool $pending): void
    {
        $usage = [
            'charged_mu' => $charged, 'max_mu' => $run->context['max_mu'] ?? null,
            'price_version' => $run->context['price_version'], 'pending' => $pending,
        ];
        DB::transaction(function () use ($run, $sink, $usage): void {
            $current = AiRun::lockForUpdate()->find($run->id);
            if (! $current || ! $current->isActive()) {
                return;
            }
            $run->forceFill(['usage' => $usage, 'heartbeat_at' => now()])->saveQuietly();
            $sink->emit('billing', $usage);
        });
    }
}
