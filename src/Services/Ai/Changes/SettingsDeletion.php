<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\DB;
use Templite\Cms\Http\Controllers\Api\GlobalSettingsController;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Tools\DeleteSettingsNodeTool;
use Templite\Cms\Services\CacheManager;

final class SettingsDeletion
{
    private const TABLES = ['global_field_pages', 'global_field_sections', 'global_fields', 'global_field_values'];

    private function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->lockForUpdate()->get()->mapWithKeys(
                static fn ($row) => [$row->id => (array) $row]
            )->all();
        }

        return $state;
    }

    public function revision(): string
    {
        return hash('sha256', serialize($this->state()));
    }

    public function snapshot(array $args): array
    {
        $revision = $this->revision();
        $report = app(DeleteSettingsNodeTool::class)->execute($args, null);
        if (($report['status'] ?? '') !== 'confirmation_required') {
            throw new ConnectionError('SHARED_INVALID');
        }
        $target = 'Удаление · '.$report['name'];
        unset($report['status'], $report['message']);
        $before = $report + ['reversible' => true];
        $pages = [];
        $revision = hash('sha256', serialize([$revision, $before]));

        return compact('revision', 'target', 'before', 'pages');
    }

    public function apply(array $args): array
    {
        $before = $this->state();
        $result = app(DeleteSettingsNodeTool::class)->execute($args + ['confirm' => true], null);
        if (($result['status'] ?? '') !== 'deleted') {
            throw new ConnectionError('SHARED_INVALID');
        }
        $after = $this->state();
        $backup = [];
        foreach ($before as $table => $rows) {
            foreach ($rows as $id => $row) {
                if ($row !== ($after[$table][$id] ?? null)) {
                    $backup[$table][] = $row;
                }
            }
        }
        if (! $backup) {
            throw new ConnectionError('SHARED_INVALID');
        }

        return $backup;
    }

    public function restore(array $args, array $backup): void
    {
        // Recreate parents before their descendants. Null-on-delete links are restored in place.
        foreach (self::TABLES as $table) {
            $rows = $backup[$table] ?? [];
            while ($rows) {
                $count = count($rows);
                foreach ($rows as $i => $row) {
                    if (isset($row['parent_id']) && ! DB::table($table)->where('id', $row['parent_id'])->exists()) {
                        continue;
                    }
                    DB::table($table)->updateOrInsert(['id' => $row['id']], $row);
                    unset($rows[$i]);
                }
                if ($count === count($rows)) {
                    throw new ConnectionError('REVIEW_CHANGED');
                }
            }
        }
        app(CacheManager::class)->invalidateGlobalFields();
        app(GlobalSettingsController::class)->logAction('restore', 'global_settings', $args['id'], ['entity' => $args['kind']]);
    }
}
