<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\GlobalField;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\GlobalFieldsResolver;

class GetGlobalValueTool implements Tool
{
    use ChecksSettingsPermission, PaginatesResults;

    public function __construct(private readonly GlobalFieldsResolver $resolver) {}

    public function name(): string
    {
        return 'get_global_value';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'key' => ['type' => 'string', 'description' => 'Ключ корневого поля из list_global_fields'],
                ...$this->paginationSchema(),
            ],
            'required' => ['key'],
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyIfNoSettingsPermission('settings.view')) {
            return $denied;
        }
        $input = validator($args, ['key' => 'required|string', ...$this->paginationRules()])->validate();
        $key = $input['key'];
        $field = GlobalField::whereNull('parent_id')->where('key', $key)->first();
        if (!$field) {
            return ['error' => 'global_field_not_found', 'key' => $key];
        }

        $live = $ctx?->isSettingsEditorOpen('values') && array_key_exists($key, $ctx->settingsValues);
        $result = ['key' => $key, 'type' => $field->type, 'live' => $live];
        if (!$field->isRepeater()) {
            return $result + ['value' => $live ? $ctx->settingsValues[$key] : $this->resolver->resolveField($field)];
        }

        $offset = (int) ($input['offset'] ?? 0);
        $limit = (int) ($input['limit'] ?? 20);
        if ($live) {
            $rows = (array) $ctx->settingsValues[$key];
            $total = count($rows);
            $value = array_slice($rows, $offset, $limit);
        } else {
            $total = $field->values()->whereNull('parent_id')->count();
            $value = $this->resolver->resolveField($field, $offset, $limit);
        }

        return $result + ['value' => $value, 'pagination' => $this->pagination($total, $offset, $limit, count($value))];
    }
}
