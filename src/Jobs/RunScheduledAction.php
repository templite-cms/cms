<?php

namespace Templite\Cms\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Templite\Cms\Models\ScheduledTask;
use Templite\Cms\Models\ScheduleHistory;
use Templite\Cms\Services\ActionRunner;
use Throwable;

class RunScheduledAction implements ShouldQueue
{
    use Queueable;

    public int $tries;
    public int $timeout;
    public string $key;
    private ?string $lockOwner = null;

    private function __construct(
        public int $taskId,
        public int $actionId,
        public int $queueId,
        public array $params,
        private bool $manual,
    ) {}

    // Один путь для cron и кнопки «Запустить». Блокировка действует и во
    // время ожидания воркера, и во время повторных попыток выполнения.
    public static function enqueue(ScheduledTask $task, bool $manual = false): bool
    {
        $queue = $task->queue;
        if (!$queue?->is_active || (!$manual && !$task->is_active)) {
            return false;
        }

        $job = new self($task->id, $task->action_id, $queue->id, $task->action_params ?? [], $manual);
        $job->onQueue($queue->name);
        $job->key = $task->runKey();
        $job->tries = $queue->tries;
        $job->timeout = $queue->timeout;
        if ($task->without_overlapping) {
            $lock = Cache::lock("schedule:lock:{$job->key}", 86400);
            if (!$lock->get()) {
                return false;
            }
            $job->lockOwner = $lock->owner();
        }

        try {
            Bus::dispatch($job);
        } catch (Throwable $e) {
            $job->releaseLock();
            throw $e;
        }

        return true;
    }

    public function handle(ActionRunner $runner): void
    {
        $task = ScheduledTask::with(['queue', 'action'])->find($this->taskId);
        if (!$task || (!$this->manual && !$task->is_active) || !$task->queue?->is_active
            || $task->action_id !== $this->actionId || $task->queue_id !== $this->queueId) {
            $this->releaseLock();
            return;
        }

        $start = microtime(true);
        Cache::put("schedule:running:{$this->key}", true, $this->timeout + 60);
        try {
            $runner->runScheduled($task->action, $this->params);
        } catch (Throwable $e) {
            $this->record($start, $e);
            throw $e;
        } finally {
            Cache::forget("schedule:running:{$this->key}");
        }

        $this->releaseLock();
        $this->record($start);
    }

    public function failed(?Throwable $exception): void
    {
        $this->releaseLock();
    }

    private function releaseLock(): void
    {
        if ($this->lockOwner !== null) {
            Cache::restoreLock("schedule:lock:{$this->key}", $this->lockOwner)->release();
        }
    }

    private function record(float $start, ?Throwable $error = null): void
    {
        // Ошибка журнала не должна повторно запустить уже выполненный Action.
        try {
            ScheduleHistory::create([
                'command' => $this->key,
                'status' => $error ? 'fail' : 'success',
                'duration_ms' => (int) ((microtime(true) - $start) * 1000),
                'error' => $error ? mb_substr($error->getMessage(), 0, 2000) : null,
                'ran_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
