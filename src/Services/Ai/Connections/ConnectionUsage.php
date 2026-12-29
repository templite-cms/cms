<?php

namespace Templite\Cms\Services\Ai\Connections;

use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;

final class ConnectionUsage
{
    /** Расход по сохранённой истории CMS. Резерв и итоговый баланс считает Backend AI. */
    public function summary(Manager $manager, string $id, bool $personal): array
    {
        $team = ! $personal && $manager->hasPermission('ai.connections.manage');
        $runs = AiRun::query()->where('connection_id', $id)
            ->when(! $team, fn ($query) => $query->where('manager_id', $manager->id))
            ->select(['id', 'manager_id', 'status', 'remote_run_id', 'usage'])->lazyByIdDesc();

        $totals = [];
        $active = [];
        foreach ($runs as $run) {
            $member = $run->manager_id;
            $totals[$member] ??= ['manager_id' => $member, 'charged_mu' => 0, 'pending' => false];
            $totals[$member]['charged_mu'] += $run->usage['charged_mu'] ?? 0;
            $totals[$member]['pending'] = $totals[$member]['pending'] || ($run->usage['pending'] ?? false);
            if ($run->isActive()) {
                $active[] = ['manager_id' => $member, 'run_id' => $run->remote_run_id, 'status' => $run->status];
            }
        }

        $names = Manager::query()->whereIn('id', array_keys($totals))->pluck('name', 'id');
        foreach (array_keys($totals) as $member) {
            $totals[$member]['name'] = $names->get($member) ?: 'Сотрудник №'.$member;
        }

        return ['team' => $team, 'active' => $active, 'members' => array_values($totals)];
    }
}
