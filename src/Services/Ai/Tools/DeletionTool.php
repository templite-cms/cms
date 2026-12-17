<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Support\Facades\DB;
use Templite\Cms\Services\Ai\EditorContext;

abstract class DeletionTool implements Tool
{
    use ChecksManagerPermission;

    public function name(): string
    {
        return static::NAME;
    }

    public function definition(): array
    {
        $properties = [];
        foreach (static::IDS as $key => $description) {
            $properties[$key] = ['type' => 'integer', 'minimum' => 1, 'description' => $description];
        }
        $properties['confirm'] = [
            'type' => 'boolean', 'default' => false,
            'description' => 'Без подтверждения вернётся отчёт. Передавай true только для согласованного удаления.',
        ];

        return [
            'type' => 'object', 'properties' => $properties,
            'required' => array_keys(static::IDS), 'additionalProperties' => false,
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission(static::PERMISSION)) {
            return $denied;
        }

        // MCP-клиент может вызвать шлюз напрямую, без проверки JSON Schema.
        foreach (static::IDS as $key => $description) {
            if (! is_int($args[$key] ?? null) || $args[$key] < 1) {
                return ['error' => 'validation_failed', 'message' => "{$key} должен быть положительным целым числом."];
            }
        }
        if (array_diff_key($args, static::IDS, ['confirm' => true])) {
            return ['error' => 'validation_failed', 'message' => 'Неизвестный параметр удаления. Проверь схему инструмента.'];
        }
        if (array_key_exists('confirm', $args) && ! is_bool($args['confirm'])) {
            return ['error' => 'validation_failed', 'message' => 'confirm должен быть true или false.'];
        }

        if (($args['confirm'] ?? false) !== true) {
            return $this->run($args, false);
        }

        // Повторно проверяем владельца и зависимости под блокировкой до удаления.
        return DB::transaction(fn () => $this->run($args, true));
    }

    protected function preview(array $report): array
    {
        return [
            'status' => 'confirmation_required',
            'message' => 'Ничего не удалено. Сверь объект и последствия с просьбой пользователя. Для удаления повтори вызов с confirm=true.',
        ] + $report;
    }

    abstract protected function run(array $args, bool $confirm): array;
}
