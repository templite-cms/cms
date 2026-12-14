<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\Block;
use Templite\Cms\Models\BlockType;
use Templite\Cms\Services\Ai\EditorContext;

class ListBlockTypesTool implements Tool
{
    use ChecksManagerPermission, PaginatesResults;

    public function name(): string
    {
        return 'list_block_types';
    }

    public function definition(): array
    {
        return ['type' => 'object', 'properties' => [
            ...$this->paginationSchema(),
            'block_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Только выбранный тип блока'],
            'with_fields' => ['type' => 'boolean', 'default' => false, 'description' => 'Включить полную схему полей и подключённые библиотеки'],
            'with_categories' => ['type' => 'boolean', 'default' => true, 'description' => 'Включить справочник категорий для create_block_type'],
        ]];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('blocks.view')) {
            return $denied;
        }

        $input = validator($args, [
            ...$this->paginationRules(),
            'block_id' => 'sometimes|integer|min:1',
            'with_fields' => 'sometimes|boolean',
            'with_categories' => 'sometimes|boolean',
        ])->validate();
        $offset = (int) ($input['offset'] ?? 0);
        $limit = (int) ($input['limit'] ?? 20);
        $withFields = (bool) ($input['with_fields'] ?? false);
        $query = Block::query();
        if (isset($input['block_id'])) {
            $query->whereKey($input['block_id']);
        }
        $total = $query->count();
        if ($withFields) {
            $query->with(['fields', 'libraries:id,slug']);
        }

        $blocks = $query->orderBy('name')->orderBy('id')->offset($offset)->limit($limit)
            ->get(['id', 'slug', 'name', 'block_type_id']);
        $result = [
            'block_types' => $blocks->map(fn (Block $block) => [
                'id' => $block->id,
                'slug' => $block->slug,
                'name' => $block->name,
                'category_id' => $block->block_type_id,
                ...($withFields ? GetBlockCodeTool::schema($block) : []),
            ])->all(),
            'pagination' => $this->pagination($total, $offset, $limit, $blocks->count()),
        ];

        if (isset($input['block_id'])) {
            $result['block_id'] = (int) $input['block_id'];
        }
        if ($input['with_categories'] ?? true) {
            $result['categories'] = BlockType::orderBy('order')->orderBy('id')->get(['id', 'slug', 'name'])->toArray();
        }

        return $result;
    }
}
