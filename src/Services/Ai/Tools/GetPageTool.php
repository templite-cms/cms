<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\Page;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\EditorContext;

class GetPageTool implements Tool
{
    use ChecksManagerPermission, PaginatesResults;

    public function name(): string
    {
        return 'get_page';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'page_id' => ['type' => 'integer', 'description' => 'ID страницы'],
                'with_data' => ['type' => 'boolean', 'default' => true, 'description' => 'false — только метаданные блоков, без их содержимого'],
                'with_template_data' => ['type' => 'boolean', 'default' => false, 'description' => 'Вместе с with_blocks=false возвращает полные значения полей шаблона без ограничения размера'],
                'with_blocks' => ['type' => 'boolean', 'default' => true, 'description' => 'false — только свойства страницы'],
                ...$this->paginationSchema(),
                'page_block_id' => ['type' => 'integer', 'description' => 'Один экземпляр блока этой страницы'],
            ],
            'required' => ['page_id'],
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('pages.view')) return $denied;
        $input = validator($args, [
            'page_id' => 'required|integer', 'with_data' => 'sometimes|boolean', 'with_blocks' => 'sometimes|boolean',
            'with_template_data' => 'sometimes|boolean',
            ...$this->paginationRules(), 'page_block_id' => 'sometimes|integer',
        ])->validate();
        $pageId = (int) $input['page_id'];
        $withData = (bool) ($input['with_data'] ?? true);
        $withBlocks = (bool) ($input['with_blocks'] ?? true);
        $offset = (int) ($input['offset'] ?? 0);
        $limit = (int) ($input['limit'] ?? 20);
        $blockId = isset($input['page_block_id']) ? (int) $input['page_block_id'] : null;
        if ($ctx && $ctx->isOpen() && $ctx->pageId === $pageId) {
            $all = collect($ctx->blocks)->when($blockId !== null, fn ($blocks) => $blocks->where('page_block_id', $blockId))->values();
            $blocks = $withBlocks ? $all->slice($offset, $limit)->values()->map(function ($block) use ($withData) {
                if (!$withData) unset($block['data']);
                return $block;
            })->all() : [];
            $livePage = $ctx->page;
            if (!($input['with_template_data'] ?? false)) {
                unset($livePage['template_data']);
            }
            return ['page' => $livePage, 'blocks' => $blocks, 'live' => true,
                'pagination' => $withBlocks ? $this->pagination($all->count(), $offset, $limit, count($blocks)) : null];
        }
        $page = Page::find($pageId);
        if (! $page) {
            return ['error' => 'page_not_found'];
        }
        $query = PageBlock::where('page_id', $pageId)->when($blockId !== null, fn ($q) => $q->whereKey($blockId));
        $total = $withBlocks ? (clone $query)->count() : 0;
        if (!$withData) $query->select(['id', 'page_id', 'block_id', 'preset_id', 'order', 'status', 'cache_enabled']);
        $blocks = $withBlocks ? $query->with(['block:id,slug,name', 'block.blockActions:id,block_id', $withData ? 'preset' : 'preset:id,name,type'])
            ->orderBy('order')->orderBy('id')->offset($offset)->limit($limit)->get()->map(function (PageBlock $pb) use ($withData) {
                $linked = $pb->preset_id && $pb->preset?->type === 'global';

                $item = [
                    'page_block_id' => $pb->id,
                    'block_id' => $pb->block_id,
                    'block_slug' => $pb->block?->slug,
                    'order' => $pb->order,
                    'status' => $pb->status->value,
                    // Что выводит блок: у связанного с глобальным пресетом — данные пресета
                    'linked_preset' => $linked ? ['id' => $pb->preset->id, 'name' => $pb->preset->name] : null,
                    // Блок с action держать в кэше нельзя — агенту видно, что поправить
                    'cache_enabled' => (bool) $pb->cache_enabled,
                    'has_actions' => (bool) $pb->block?->blockActions->isNotEmpty(),
                ];
                if ($withData) $item['data'] = $linked ? ($pb->preset->data ?? []) : ($pb->data ?? []);
                return $item;
            })->all() : [];

        return [
            'page' => ['id' => $page->id, 'title' => $page->title, 'url' => $page->url,
                'alias' => $page->alias, 'status' => $page->status, 'template_id' => $page->template_page_id,
                'type_id' => $page->type_id, 'parent_id' => $page->parent_id, 'bread_title' => $page->bread_title,
                'views' => $page->views, 'created_at' => $page->created_at?->toIso8601String(),
                'updated_at' => $page->updated_at?->toIso8601String(),
                'publish_at' => $page->publish_at?->toIso8601String(), 'unpublish_at' => $page->unpublish_at?->toIso8601String(),
                ...(($input['with_template_data'] ?? false) ? ['template_data' => $page->template_data] : []),
                'seo_data' => $page->seo_data, 'social_data' => $page->social_data, 'img' => $page->img],
            'blocks' => $blocks,
            'live' => false,
            'pagination' => $withBlocks ? $this->pagination($total, $offset, $limit, count($blocks)) : null,
        ];
    }
}
