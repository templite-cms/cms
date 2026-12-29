<?php

namespace Templite\Cms\Services\Ai\Changes;

use Templite\Cms\Models\AiEditorOp;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\BlockAction;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Ai\Gateway\AssistantProfile;

/** No controller calls here. Changes belong to the form of the active page. */
final class PageBlockEdits
{
    public function propose(AiRun $run, EditorContext $ctx, string $name, array $args): array
    {
        $pageId = $ctx->pageId;
        if (! $ctx->isOpen() || $pageId !== ($run->context['editor']['page_id'] ?? null)
            || $pageId !== ($args['page_id'] ?? $pageId)
            || ! in_array($name, $run->context['tools'] ?? [], true)) {
            throw new ConnectionError('ACCESS_DENIED');
        }

        $stored = PageBlock::where('page_id', $pageId)->orderBy('order')->orderBy('id')->lockForUpdate()
            ->get()->toBase()->keyBy('id');
        $visible = $ctx->page === null ? $stored->keys()->all() : array_column($ctx->blocks, 'page_block_id');
        if (($ctx->page !== null && count($visible) !== count($ctx->blocks))
            || array_filter($visible, static fn ($id) => ! is_int($id) || $id < 1)
            || array_diff($visible, $stored->keys()->all()) || count($visible) !== count(array_unique($visible))) {
            return ['error' => 'page_changed'];
        }

        $payload = ['page_id' => $pageId];
        if ($name === AssistantCatalog::ORDER) {
            $order = $args['page_block_ids'];
            if (count($visible) !== count($order) || array_diff($visible, $order) || count(array_unique($order)) !== count($order)) {
                return ['error' => 'incomplete_order', 'visible_ids' => $visible];
            }
            $payload += ['visible_ids' => $visible, 'page_block_ids' => $order, 'stored_ids' => $stored->only($visible)->keys()->all()];
        } else {
            $id = isset($args['original_position']) ? ($visible[$args['original_position'] - 1] ?? null) : $args['page_block_id'];
            if (! in_array($id, $visible, true)) {
                return ['error' => 'page_block_not_found'];
            }
            $item = $stored->get($id);
            $payload += ['page_block_id' => $id, 'block_id' => $item->block_id, 'revision' => $this->revision($item)];
            if ($name === AssistantCatalog::STATUS) {
                $payload['status'] = $args['status'];
            } elseif ($name === 'set_block_cache') {
                if ($args['enabled'] && BlockAction::where('block_id', $item->block_id)->exists()) {
                    return ['error' => 'dynamic_block', 'message' => 'Кэш общего HTML недоступен для блока с серверным действием.'];
                }
                $payload['cache_enabled'] = $args['enabled'];
            } elseif ($name === 'set_action_params') {
                if (! BlockAction::where('block_id', $item->block_id)->where('action_id', $args['action_id'])->exists()) {
                    return ['error' => 'action_not_attached'];
                }
                $payload += ['action_id' => $args['action_id'], 'params' => $args['params']];
            } else {
                throw new ConnectionError('ACCESS_DENIED');
            }
        }

        $feedback = $name === AssistantCatalog::ORDER
            ? ['original_page_block_ids' => $visible, 'new_page_block_ids' => $order]
            : ['page_block_id' => $id];

        return ['status' => 'proposed_to_editor', 'editor_op' => ['op' => $name, 'payload' => $payload]] + $feedback;
    }

    /** Called under a row lock, with the same manager and transaction as the form save. */
    public function checkForSave(Manager $manager, PageBlock $item, array $opIds, array $values): void
    {
        $tools = app(AssistantProfile::class)->context($manager, ['page_id' => $item->page_id])['tools'];
        $ops = AiEditorOp::where('manager_id', $manager->id)->where('target_type', 'page')
            ->where('target_id', (string) $item->page_id)->where('status', AiEditorOp::APPLIED)
            ->whereIn('id', $opIds)->orderBy('id')->lockForUpdate()->get();
        abort_unless($ops->count() === count($opIds), 404);
        $revision = $this->revision($item);
        foreach ($ops as $op) {
            $name = $op->op['op'];
            $payload = $op->op['payload'];
            abort_unless(in_array($name, AssistantCatalog::EDITOR, true) && in_array($name, $tools, true)
                && ($payload['page_block_id'] ?? null) === $item->id && $payload['page_id'] === $item->page_id, 403);
            abort_if(($payload['revision'] ?? null) !== $revision, 409, 'Блок уже изменён. Обновите страницу перед повторной правкой.');
            if ($name === 'set_action_params') {
                abort_unless(BlockAction::where('block_id', $item->block_id)->where('action_id', $payload['action_id'])
                    ->lockForUpdate()->first(), 409, 'Действие больше не подключено.');
            }
            if ($name === 'set_block_cache' && ($values['cache_enabled'] ?? false)) {
                abort_if(BlockAction::where('block_id', $item->block_id)->lockForUpdate()->first(), 409, 'У блока есть серверные действия.');
            }
        }
    }

    private function revision(PageBlock $item): string
    {
        return hash('sha256', serialize($item->getRawOriginal()));
    }
}
