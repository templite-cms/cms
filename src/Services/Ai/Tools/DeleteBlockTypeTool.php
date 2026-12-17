<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Http\Controllers\Api\BlockController;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\BlockCodeVersion;
use Templite\Cms\Models\BlockField;
use Templite\Cms\Models\PageBlock;

class DeleteBlockTypeTool extends DeletionTool
{
    protected const NAME = 'delete_block_type';

    protected const PERMISSION = 'blocks.delete';

    protected const IDS = ['block_id' => 'ID блока из list_block_types.block_types, не category_id'];

    protected function run(array $args, bool $confirm): array
    {
        // Блок каталога в модели CMS называется Block. BlockType — его категория.
        $block = Block::when($confirm, fn ($query) => $query->lockForUpdate())->find($args['block_id']);
        if (! $block) {
            return ['error' => 'block_not_found'];
        }

        $report = [
            'block_id' => $block->id, 'slug' => $block->slug, 'name' => $block->name,
            'fields_count' => $block->fields()->count(),
            'presets_count' => $block->presets()->count(),
            'versions_count' => BlockCodeVersion::where('block_id', $block->id)->count(),
            'instances_count' => $block->pageBlocks()->count(),
        ];

        // FK на page_blocks каскадный. Удалять контент страниц разрешено только поэкземплярно.
        if ($report['instances_count'] > 0) {
            if ($this->denyWithoutPermission('pages.view')) {
                return [
                    'error' => 'block_in_use',
                    'message' => 'Блок используется на страницах. Для просмотра списка экземпляров требуется право pages.view.',
                ] + $report;
            }

            $report['used_on'] = $block->pageBlocks()->orderBy('id')->limit(20)->get(['id', 'page_id', 'status'])
                ->map(fn (PageBlock $item) => [
                    'page_id' => $item->page_id, 'page_block_id' => $item->id, 'status' => $item->status->value,
                ])->all();

            return [
                'error' => 'block_in_use',
                'message' => 'Блок используется на страницах. В used_on показано до 20 экземпляров. Удалить один экземпляр со страницы можно через remove_block_from_page.',
            ] + $report;
        }

        // parent_id в БД не гарантирует, что дочернее поле принадлежит тому же блоку.
        $fields = $block->fields()->reorder()->select('id');
        if (BlockField::whereIn('parent_id', $fields)->whereNotIn('id', $fields)->exists()) {
            return ['error' => 'invalid_field_tree'];
        }

        if (! $confirm) {
            return $this->preview($report);
        }

        $controller = app(BlockController::class);
        $controller->destroy($block->id);
        $controller->logAction('delete', 'block', $block->id, ['name' => $block->name, 'slug' => $block->slug]);

        return ['status' => 'deleted'] + $report;
    }
}
