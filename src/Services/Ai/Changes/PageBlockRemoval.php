<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Collection;
use Templite\Cms\Models\AiEditorOp;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Ai\Gateway\AssistantProfile;

final class PageBlockRemoval
{
    /** Resolve the exact instances in the local editor, including blocks beyond the first get_page result. */
    public function operation(AiRun $run, EditorContext $editor, array $args): ?array
    {
        $pageId = $editor->pageId;
        if (! $editor->isOpen() || $pageId !== $args['page_id'] || $pageId !== ($run->context['editor']['page_id'] ?? null)
            || ! in_array(AssistantCatalog::REMOVE, $run->context['tools'] ?? [], true)
            || ! AssistantCatalog::valid(AssistantCatalog::REMOVE, (object) $args)) {
            throw new ConnectionError('ACCESS_DENIED');
        }

        $rows = $this->instances($pageId);
        $visible = $editor->page === null ? $rows->keys()->all() : array_column($editor->blocks, 'page_block_id');
        if (($editor->page !== null && count($visible) !== count($editor->blocks))
            || array_filter($visible, static fn ($id) => ! is_int($id) || $id < 1)
            || count(array_unique($visible)) !== count($visible) || array_diff($visible, $rows->keys()->all())) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        $ids = match ($args['mode']) {
            'except_first' => array_slice($visible, 1),
            'all' => $visible,
            'selected' => $args['page_block_ids'],
        };
        if (! $ids) {
            return null;
        }
        if (array_diff($ids, $visible)) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        return ['op' => 'remove_page_blocks', 'payload' => [
            'page_id' => $pageId, 'visible_ids' => $visible, 'page_block_ids' => $ids,
            'stored_ids' => $rows->only($visible)->keys()->all(), 'revision' => $this->revision($rows, $ids),
        ]];
    }

    /** Called within the page save transaction. The browser only supplies claimed operation IDs. */
    public function claimForSave(Manager $manager, int $pageId, array $opIds): Collection
    {
        $tools = app(AssistantProfile::class)->context($manager, ['page_id' => $pageId])['tools'];
        abort_unless(in_array(AssistantCatalog::REMOVE, $tools, true), 403);
        $ops = AiEditorOp::where('manager_id', $manager->id)->where('target_type', 'page')
            ->where('target_id', (string) $pageId)->where('status', AiEditorOp::APPLIED)
            ->whereIn('id', $opIds)->orderBy('id')->lockForUpdate()->get();
        abort_unless($ops->count() === count($opIds), 404);

        $rows = $this->instances($pageId);
        $ids = [];
        foreach ($ops as $op) {
            $payload = $op->op['payload'];
            abort_unless($op->op['op'] === 'remove_page_blocks' && $payload['page_id'] === $pageId, 403);
            if (isset($payload['saved'])) {
                continue;
            }

            $targets = $payload['page_block_ids'];
            if (array_intersect($ids, $targets) || $rows->only($payload['visible_ids'])->keys()->all() !== ($payload['stored_ids'] ?? $payload['visible_ids'])
                || $payload['revision'] !== $this->revision($rows, $targets)) {
                throw new ConnectionError('PAGE_CHANGED');
            }
            $ids = [...$ids, ...$targets];
            $op->update(['op' => ['op' => 'remove_page_blocks', 'payload' => $payload + ['saved' => true]]]);
        }

        return $rows->only($ids);
    }

    private function instances(int $pageId): Collection
    {
        Page::lockForUpdate()->findOrFail($pageId);

        return PageBlock::where('page_id', $pageId)->orderBy('order')->orderBy('id')->lockForUpdate()->get()->toBase()->keyBy('id');
    }

    private function revision(Collection $rows, array $ids): string
    {
        return hash('sha256', serialize($rows->only($ids)->map->getRawOriginal()->all()));
    }
}
