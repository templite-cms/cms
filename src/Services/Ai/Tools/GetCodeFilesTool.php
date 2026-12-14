<?php

namespace Templite\Cms\Services\Ai\Tools;

use Laravel\Sanctum\PersonalAccessToken;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Mcp\McpCodeFiles;

class GetCodeFilesTool implements Tool
{
    public function __construct(private readonly McpCodeFiles $files) {}

    public function name(): string
    {
        return 'get_code_files';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'block_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID типа блока из list_block_types'],
                'template_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID шаблона из list_templates'],
                'component_slug' => ['type' => 'string', 'description' => 'Slug из list_components'],
                'parts' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'uniqueItems' => true,
                    'items' => ['type' => 'string', 'enum' => McpCodeFiles::PARTS],
                    'description' => 'По умолчанию все существующие файлы',
                ],
                'delivery' => [
                    'type' => 'string', 'enum' => ['links', 'local'], 'default' => 'links',
                    'description' => 'links — ссылки для загрузки с тем же Bearer-токеном. local — прокси скачает файлы во временный каталог на своей машине',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        $selectors = ['block_id', 'template_id', 'component_slug'];
        $keys = array_intersect($selectors, array_keys($args));
        if (count($keys) !== 1 || array_diff_key($args, $this->definition()['properties'])) {
            return ['error' => 'validation_failed', 'hint' => 'Выбери ровно один объект через block_id, template_id или component_slug. Допустимы только parts и delivery.'];
        }
        $input = validator($args, [
            'block_id' => 'sometimes|required|integer|min:1',
            'template_id' => 'sometimes|required|integer|min:1',
            'component_slug' => 'sometimes|required|string|max:255|regex:/^[a-zA-Z0-9_-]+$/D',
            'parts' => 'sometimes|required|array|list|min:1|max:3',
            'parts.*' => 'required|string|distinct|in:'.implode(',', McpCodeFiles::PARTS),
            'delivery' => 'sometimes|required|string|in:links,local',
        ])->validate();

        $manager = auth()->user();
        $token = $manager?->currentAccessToken();
        $selector = reset($keys);
        if (!$token instanceof PersonalAccessToken || !$manager->hasPermission(McpCodeFiles::permission($selector))) {
            return ['error' => 'forbidden'];
        }

        $result = $this->files->links($token, $selector, $input[$selector], $input['parts'] ?? McpCodeFiles::PARTS);
        if (isset($result['files']) && ($input['delivery'] ?? null) === 'local'
            && $token->can('mcp:code') && $manager->hasPermission(McpCodeFiles::permission($selector, 'code'))) {
            $editable = $this->files->editable($selector, $input[$selector]);
            if ($editable) {
                $result['upload_target'] = $editable['target'];
            }
        }

        return $result;
    }
}
