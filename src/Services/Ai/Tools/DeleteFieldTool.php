<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Http\Controllers\Api\BlockFieldController;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\BlockField;
use Templite\Cms\Models\TemplatePage;
use Templite\Cms\Services\CacheManager;

abstract class DeleteFieldTool extends DeletionTool
{
    protected function run(array $args, bool $confirm): array
    {
        $ownerKey = static::OWNER === Block::class ? 'block_id' : 'template_id';
        /** @var Block|TemplatePage|null $owner */
        $owner = (static::OWNER)::find($args[$ownerKey]);
        // У полей обоих видов одна таблица. Связь проверяет и ID, и тип владельца.
        $field = $owner?->fields()->when($confirm, fn ($query) => $query->lockForUpdate())->find($args['field_id']);
        if (! $field) {
            return ['error' => 'field_not_found'];
        }

        $report = [
            $ownerKey => $owner->id, 'slug' => $owner->slug, 'field_id' => $field->id,
            'name' => $field->name, 'key' => $field->key, 'parent_id' => $field->parent_id,
            'descendants_count' => 0, 'stored_values_preserved' => true,
        ];
        // parent_id ссылается только на ID. Не допускаем каскад на чужие поля
        // даже при повреждённой структуре после импорта.
        $ids = [$field->id];
        while ($ids) {
            $children = BlockField::whereIn('parent_id', $ids)
                ->when($confirm, fn ($query) => $query->lockForUpdate())
                ->get(['id', 'fieldable_id', 'fieldable_type']);
            foreach ($children as $child) {
                if ($child->id === $field->id || $child->fieldable_type !== $field->fieldable_type
                    || $child->fieldable_id !== $field->fieldable_id) {
                    return ['error' => 'invalid_field_tree'];
                }
            }
            $ids = $children->modelKeys();
            $report['descendants_count'] += count($ids);
        }

        if (! $confirm) {
            return $this->preview($report);
        }

        app(BlockFieldController::class)->destroy($field->id);
        if ($owner instanceof Block) {
            app(CacheManager::class)->invalidateBlockType($owner->id);
        }

        return ['status' => 'deleted'] + $report;
    }
}
