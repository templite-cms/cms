<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Services\Ai\Connections\ConnectionError;

final readonly class CommandJournal
{
    public function __construct(private GatewayCatalog $catalog) {}

    /** После проверки допуска, до обращения к Gateway. В cms-1 имя однозначно задаёт шаг. */
    public function completed(AiRun $run, ?string $prior): ?array
    {
        $name = $prior === null ? GatewayCatalog::READ : GatewayCatalog::PROPOSE;
        $result = $this->commands($run, $prior)->firstWhere('name', $name)?->result;

        return $result === null ? null : json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param Closure(AiRun, array):array $execute Только локальные операции в той же БД. */
    public function once(AiRun $run, stdClass $command, ?string $prior, Closure $execute): array
    {
        return DB::transaction(function () use ($run, $command, $prior, $execute): array {
            $locked = AiRun::lockForUpdate()->findOrFail($run->id);
            if ($locked->status !== AiRun::RUNNING || $locked->cancel_requested_at
                || $locked->remote_run_id !== $run->remote_run_id || $locked->context !== $run->context
                || $locked->manager_id !== $run->manager_id) {
                throw new ConnectionError('GRANT_DENIED');
            }

            // Каталог заново собирает аргументы в порядке схемы, сохраняя типы.
            $arguments = $this->catalog->arguments($command, $locked->context, $prior);
            $fingerprint = hash('sha256', serialize([$command->name, $prior, $arguments, $locked->context['revision']]));
            foreach ($this->commands($locked, $prior) as $row) {
                if ($row->command_id === $command->command_id && hash_equals($row->fingerprint, $fingerprint)) {
                    return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
                }
                if ($row->command_id === $command->command_id || $row->name === $command->name) {
                    throw new ConnectionError('REQUEST_CONFLICT');
                }
            }

            $result = $execute($locked, $arguments);
            DB::table('cms_ai_command_results')->insert([
                'run_id' => $locked->id, 'command_id' => $command->command_id, 'name' => $command->name,
                'fingerprint' => $fingerprint, 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return $result;
        });
    }

    /** В чате один инструмент может вызываться несколько раз за ход. */
    public function assistant(AiRun $run, int $step, array $call, Closure $execute): array
    {
        return DB::transaction(function () use ($run, $step, $call, $execute) {
            $locked = AiRun::lockForUpdate()->findOrFail($run->id);
            if ($locked->status !== AiRun::RUNNING || $locked->cancel_requested_at
                || $locked->remote_run_id !== $run->remote_run_id || $locked->manager_id !== $run->manager_id
                || $locked->context !== $run->context || ($locked->context['profile'] ?? null) !== 'assistant') {
                throw new ConnectionError('GRANT_DENIED');
            }
            $name = 's'.$step;
            $fingerprint = hash('sha256', serialize([$step, $call]));
            $row = DB::table('cms_ai_command_results')->where('run_id', $run->id)
                ->where(fn ($q) => $q->where('name', $name)->orWhere('command_id', $call['id']))->first();
            if ($row) {
                if (! hash_equals($row->fingerprint, $fingerprint)) {
                    throw new ConnectionError('REQUEST_CONFLICT');
                }

                return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
            }
            $result = $execute();
            DB::table('cms_ai_command_results')->insert([
                'run_id' => $run->id, 'command_id' => $call['id'], 'name' => $name, 'created_at' => now(),
                'fingerprint' => $fingerprint, 'result' => json_encode($result, JSON_THROW_ON_ERROR),
            ]);

            return $result;
        });
    }

    private function commands(AiRun $run, ?string $prior): Collection
    {
        $rows = DB::table('cms_ai_command_results')->where('run_id', $run->id)->get();
        if ($prior !== null && $rows->firstWhere('name', GatewayCatalog::READ)?->command_id !== $prior) {
            throw new ConnectionError('REQUEST_CONFLICT');
        }

        return $rows;
    }
}
