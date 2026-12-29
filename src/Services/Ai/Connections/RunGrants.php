<?php

namespace Templite\Cms\Services\Ai\Connections;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\Runs\RunFinalizer;
use Throwable;

final readonly class RunGrants
{
    public function __construct(private AccountApi $api, private SharedConnections $shared) {}

    /**
     * Вызывается до передачи локального ID в очередь. Проверка объекта обязательна
     * на старте и при каждом получении разрешения в воркере.
     *
     * @param  callable(Manager, AiRun):bool  $canAccess
     */
    public function issue(AiRun $run, string $payer, string $estimate, ?int $maxMu, callable $canAccess): void
    {
        $manager = $this->manager($run, $canAccess);
        $metered = ($run->context['catalog_version'] ?? null) === 'cms-2' && ($run->context['profile'] ?? null) === 'assistant';
        if (! $manager->is(auth('manager')->user()) || $run->remote_run_id || ! AccountApi::validId($payer)
            || ! AccountApi::validId($estimate) || ($metered ? $maxMu !== null : $maxMu < 1)) {
            throw new ConnectionError('GRANT_DENIED');
        }
        // Ровно одна попытка выдачи на ход. Конкурентный запрос не сменит плательщика
        // и не отменит чужой резерв при получении ответа без run_token.
        $claimed = AiRun::whereKey($run->id)->where('manager_id', $manager->id)
            ->where('status', AiRun::QUEUED)->whereNull('cancel_requested_at')->whereNull('connection_mode')
            ->where(fn ($query) => $query->whereNull('connection_id')->orWhere('connection_id', $payer))
            ->update(['connection_id' => $payer, 'connection_mode' => 'pending']);
        if (! $claimed) {
            throw new ConnectionError('GRANT_DENIED');
        }
        $requestId = hash('sha256', AccountApi::installation().'/run/'.$run->id);
        try {
            [$mode, $device, $grant] = app(Payers::class)->authorizeRun(
                $manager, $payer, $estimate, $maxMu, $requestId, $run->context['catalog_version'] ?? 'cms-1', ($run->context['profile'] ?? null) === 'site',
            );
            DB::transaction(function () use ($run, $payer, $mode, $device, $grant, $canAccess, $metered): void {
                $locked = AiRun::lockForUpdate()->find($run->id);
                if (! $locked || $locked->connection_id !== $payer || $locked->remote_run_id || $locked->manager_id !== $run->manager_id) {
                    throw new ConnectionError('GRANT_DENIED');
                }
                $manager = $this->manager($locked, $canAccess);
                if ($mode === 'shared' && ! $this->shared->allowed($payer, $manager)) {
                    throw new ConnectionError('ACCESS_DENIED');
                }
                $locked->forceFill([
                    'connection_mode' => $mode, 'remote_run_id' => $grant['run_id'],
                ])->save();
                $expires = strtotime($grant['expires_at']);
                if (! $metered) {
                    $expires = min($expires, now()->addMinutes(15)->timestamp);
                }
                $row = [
                    'run_id' => $locked->id, 'manager_id' => $manager->id, 'device' => $device,
                    'connection_id' => $payer, 'remote_run_id' => $grant['run_id'],
                    'expires_at' => now()->setTimestamp($expires)->toDateTimeString(),
                ];
                DB::table('cms_ai_run_grants')->insert($row + [
                    'ciphertext' => Crypt::encryptString($this->prefix((object) $row).$this->binding($mode).'|'.$grant['run_token']),
                ]);
            });
        } catch (Throwable $e) {
            app(RunFinalizer::class)->finalize($run, AiRun::FAILED, [
                'code' => 'grant_denied', 'message' => 'Не удалось получить разрешение задачи.',
            ]);
            if (isset($grant)) {
                $this->api->closeRun($grant['run_id'], $grant['run_token'], false);
            }
            throw $e;
        }
    }

    /** @param callable(Manager, AiRun):bool $canAccess */
    public function forStep(int $runId, callable $canAccess): string
    {
        return $this->resolve($runId, $canAccess)['token'];
    }

    /** Повторный допуск после ответа Gateway. Инструмент получает автора без токена. */
    public function forAction(int $runId, callable $canAccess): Manager
    {
        return $this->resolve($runId, $canAccess)['manager'];
    }

    /** @return array{manager: Manager, token: string} */
    private function resolve(int $runId, callable $canAccess): array
    {
        $row = DB::table('cms_ai_run_grants')->where('run_id', $runId)->first();
        if (! $row || $row->closing) {
            throw new ConnectionError('GRANT_DENIED');
        }
        try {
            $run = AiRun::find($runId);
            if (! $run || $run->remote_run_id !== $row->remote_run_id || $run->connection_id !== $row->connection_id
                || $run->manager_id !== (int) $row->manager_id || ! in_array($run->connection_mode, ['personal', 'shared'], true)) {
                throw new ConnectionError('GRANT_DENIED');
            }
            $manager = $this->manager($run, $canAccess);
            if ($run->connection_mode === 'shared' && (! $this->shared->ready() || ! $this->shared->allowed($row->connection_id, $manager))) {
                throw new ConnectionError('ACCESS_DENIED');
            }

            return ['manager' => $manager, 'token' => $this->token($row, $run->connection_mode)];
        } catch (ConnectionError $e) {
            $this->stop(['run_id' => $runId]);
            throw $e;
        }
    }

    private function manager(AiRun $run, callable $canAccess): Manager
    {
        $manager = Manager::find($run->manager_id);
        if (! $run->isActive() || $run->cancel_requested_at || ! $manager?->is_active || ! $manager->hasPermission('ai.use')
            || ! $run->session()->where('manager_id', $manager->id)->exists() || ! $canAccess($manager, $run)) {
            throw new ConnectionError('GRANT_DENIED');
        }

        return $manager;
    }

    private function prefix(object $row): string
    {
        return implode('|', [AccountApi::installation(), $row->run_id, $row->remote_run_id, $row->manager_id,
            $row->device, $row->connection_id, $row->expires_at]).'|';
    }

    private function binding(string $mode): string
    {
        return $mode === 'shared' ? hash('sha256', (string) config('templite-ai.master_key')) : 'personal';
    }

    private function token(object $row, ?string $mode = null): string
    {
        if (strtotime($row->expires_at) <= now()->timestamp) {
            throw new ConnectionError('GRANT_DENIED');
        }
        try {
            $payload = Crypt::decryptString($row->ciphertext);
        } catch (DecryptException) {
            throw new ConnectionError('GRANT_DENIED');
        }
        $prefix = $this->prefix($row);
        [$binding, $token] = array_pad(explode('|', substr($payload, strlen($prefix)), 2), 2, '');
        if (! str_starts_with($payload, $prefix) || ($mode !== null && ! hash_equals($this->binding($mode), $binding))
            || ! preg_match('/\Art_[a-f0-9]{64}\z/', $token)) {
            throw new ConnectionError('GRANT_DENIED');
        }

        return $token;
    }

    public function stop(array $where): void
    {
        if (! $where) {
            throw new ConnectionError('GRANT_DENIED');
        }
        foreach (DB::table('cms_ai_run_grants')->where($where)->whereNull('closing')->pluck('run_id') as $id) {
            AiRun::whereKey($id)->whereIn('status', AiRun::ACTIVE)->update(['cancel_requested_at' => now()]);
            $this->close($id, false);
            $run = AiRun::find($id);
            if ($run && ! $run->started_at && $run->isActive()) {
                app(RunFinalizer::class)->finalize($run, AiRun::CANCELLED, [
                    'code' => 'cancelled', 'message' => 'Разрешение задачи отозвано.',
                ], fn (AiRun $current) => ! $current->started_at);
            }
        }
    }

    public function close(int $id, bool $finished): void
    {
        $changed = DB::table('cms_ai_run_grants')->where('run_id', $id)->whereNull('closing')
            ->update(['closing' => $finished ? 'finish' : 'cancel']);
        if ($changed) {
            DB::afterCommit(fn () => $this->settle($id));
        }
    }

    private function settle(int $id): void
    {
        $row = DB::table('cms_ai_run_grants')->where('run_id', $id)->whereNotNull('closing')->first();
        if (! $row) {
            return;
        }
        try {
            $this->api->closeRun($row->remote_run_id, $this->token($row), $row->closing === 'finish');
        } catch (ConnectionError $e) {
            // До истечения разрешения планировщик повторяет только закрытие, шаг уже запрещён.
            if (! in_array($e->reason, ['GRANT_DENIED', 'TOKEN_EXPIRED', 'INVALID_TOKEN', 'ACCESS_DENIED'], true)) {
                return;
            }
        }
        DB::table('cms_ai_run_grants')->where('run_id', $id)->delete();
    }

    public function sweep(): void
    {
        // Если PHP завершился между закреплением плательщика и ответом API,
        // прерванный ход не должен навсегда задерживать очередь диалога.
        $stalled = AiRun::whereNotNull('connection_id')->whereNull('remote_run_id')
            ->where('status', AiRun::QUEUED)->where('updated_at', '<', now()->subMinutes(2));
        foreach ($stalled->get() as $run) {
            app(RunFinalizer::class)->finalize($run, AiRun::INTERRUPTED, [
                'code' => 'grant_lost', 'message' => 'Не удалось сохранить разрешение. Запросите новую оценку.',
            ], fn (AiRun $current) => ! $current->remote_run_id);
        }
        foreach (DB::table('cms_ai_run_grants')->get() as $row) {
            if ($row->closing) {
                $this->settle($row->run_id);

                continue;
            }
            $run = AiRun::find($row->run_id);
            if (! $run || ! $run->isActive()) {
                $this->close($row->run_id, $run?->status === AiRun::COMPLETED);

                continue;
            }
            $manager = Manager::find($row->manager_id);
            if (strtotime($row->expires_at) <= now()->timestamp || $run->cancel_requested_at
                || ! $manager?->is_active || ! $manager->hasPermission('ai.use')
                || ($run->connection_mode === 'shared' && ! $this->shared->allowed($row->connection_id, $manager))) {
                $this->stop(['run_id' => $row->run_id]);
            }
        }
    }
}
