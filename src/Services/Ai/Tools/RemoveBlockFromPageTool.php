<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Http\Controllers\Api\PageBlockController;
use Templite\Cms\Models\PageBlock;

class RemoveBlockFromPageTool extends DeletionTool
{
    protected const NAME = 'remove_block_from_page';

    protected const PERMISSION = 'pages.edit';

    protected const IDS = [
        'page_id' => 'ID страницы из list_pages',
        'page_block_id' => 'ID экземпляра из get_page, поле page_block_id',
    ];

    protected function run(array $args, bool $confirm): array
    {
        $instance = PageBlock::where('page_id', $args['page_id'])
            ->when($confirm, fn ($query) => $query->lockForUpdate())
            ->find($args['page_block_id']);
        if (! $instance) {
            return ['error' => 'page_block_not_found'];
        }

        $report = [
            'page_id' => $instance->page_id, 'page_block_id' => $instance->id,
            'block_id' => $instance->block_id, 'block_slug' => $instance->block->slug,
            'block_status' => $instance->status->value, 'order' => $instance->order,
            'preset_id' => $instance->preset_id,
        ];
        if (! $confirm) {
            return $this->preview($report);
        }

        // Штатное удаление сбрасывает HTML-кэш, пересобирает CSS/JS и пишет аудит.
        app(PageBlockController::class)->destroy($instance->id);

        return ['status' => 'deleted'] + $report;
    }
}
