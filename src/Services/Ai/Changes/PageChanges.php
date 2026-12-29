<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\DB;
use Templite\Cms\Enums\PageBlockStatus;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\ManagerLog;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Gateway\CoffeeProfile;
use Templite\Cms\Services\Ai\Gateway\GatewayCatalog;

final readonly class PageChanges
{
    public function __construct(
        private CoffeeProfile $profile,
        private GatewayCatalog $catalog,
        private DraftCleanup $cleanup,
    ) {}

    /** В одной транзакции с событием proposal, пока ход и страница заблокированы. */
    public function record(AiRun $run, array $proposal): AiChangeSet
    {
        $manager = Manager::findOrFail($run->manager_id);
        $base = $this->profile->comparison($manager, $run->context['page_id'], lock: true);
        if ($base['revision'] !== $run->context['revision']) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        $change = $this->addition($proposal, $run);
        $set = AiChangeSet::firstOrCreate([
            'run_id' => $run->id, 'command_id' => $proposal['command_id'],
        ], ['base' => $base, 'changes' => [$change], 'status' => AiChangeSet::PENDING]);
        if ($set->changes != [$change]) {
            throw new ConnectionError('REQUEST_CONFLICT');
        }

        return $set;
    }

    /** Просмотр и решение работают локально, в том числе после закрытия резерва. */
    public function review(
        Manager $author,
        int $id,
        ?string $decision = null,
        ?string $version = null,
        bool $keepContacts = false,
    ): array {
        $proposal = AiChangeSet::whereHas('run', fn ($query) => $query->where('manager_id', $author->id))->findOrFail($id);
        abort_if(in_array($proposal->base['kind'] ?? null, ['image', 'image_review', 'site'], true), 404);
        if (($proposal->base['kind'] ?? null) === 'shared') {
            abort_if($keepContacts, 422);

            return app(SharedChanges::class)->review($author, $id, $decision, $version);
        }
        if (($proposal->base['kind'] ?? null) === 'code') {
            abort_if($keepContacts, 422);

            return app(CodeChanges::class)->review($author, $id, $decision, $version);
        }

        return DB::transaction(function () use ($author, $id, $decision, $version, $keepContacts): array {
            $manager = Manager::lockForUpdate()->findOrFail($author->id);
            $set = AiChangeSet::whereHas('run', fn ($query) => $query->where('manager_id', $manager->id))
                ->lockForUpdate()->findOrFail($id);
            $run = $set->run()->lockForUpdate()->firstOrFail();
            abort_unless($run->connection_id && $run->session()->where('manager_id', $manager->id)->exists(), 404);
            CoffeeProfile::checkContract($run->context);
            if (! in_array($run->status, [AiRun::COMPLETED, AiRun::INTERRUPTED], true) || $run->cancel_requested_at) {
                throw new ConnectionError('REVIEW_UNAVAILABLE');
            }

            $current = $this->current($manager, $run);
            $change = $this->addition($set->changes[0], $run);
            $review = $this->describe($set, $current, $change);
            if ($decision === 'apply' && $set->status === AiChangeSet::APPLIED
                && $keepContacts !== ($set->recovery['keep_contacts'] ?? false)) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            $replayed = ($decision === 'apply' && $set->status === AiChangeSet::APPLIED)
                || ($decision === 'discard' && $set->status === AiChangeSet::DISCARDED)
                || ($decision === 'restore' && $set->status === AiChangeSet::RESTORED);
            if ($decision === null || $replayed) {
                return $review;
            }
            if ($review['version'] === null || ! hash_equals($review['version'], (string) $version)) {
                throw new ConnectionError('REVIEW_CHANGED');
            }

            if ($decision === 'restore' && $review['can_restore']) {
                $this->removeDraft($run, $set, $change);
                $current = $this->current($manager, $run);
                if (($current['revision'] ?? null) !== $set->base['revision']) {
                    throw new ConnectionError('REVIEW_CHANGED');
                }
                $set->status = AiChangeSet::RESTORED;
            } elseif ($decision === 'discard' && $set->status === AiChangeSet::PENDING) {
                $set->status = AiChangeSet::DISCARDED;
            } elseif ($decision === 'rebase' && $review['can_rebase']) {
                // Новая база требует отдельного просмотра и подтверждения.
                $set->base = $current;
            } elseif ($decision === 'apply' && $review['status'] === AiChangeSet::PENDING) {
                $contacts = [];
                if ($keepContacts) {
                    if (! $review['contacts']) {
                        throw new ConnectionError('REVIEW_CHANGED');
                    }
                    $contacts = LocalContacts::resolve($change, $review['contacts']);
                }
                [$id, $shift] = $this->insertDraft($run, $change, $contacts);
                $current = $this->profile->comparison($manager, $change['page_id'], lock: true);
                $set->page_block_id = $id;
                $set->recovery = ['revision' => $current['revision'], 'shift' => $shift, 'keep_contacts' => $keepContacts];
                $set->status = AiChangeSet::APPLIED;
            } else {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            $set->save();

            return $this->describe($set, $current, $change);
        }, 3);
    }

    private function current(Manager $manager, AiRun $run): ?array
    {
        try {
            return $this->profile->comparison($manager, $run->context['page_id'], lock: true);
        } catch (ConnectionError $e) {
            if (in_array($e->reason, ['PAGE_CHANGED', 'NO_COFFEE_BLOCK'], true)) {
                return null;
            }

            throw $e;
        }
    }

    private function addition(array $action, AiRun $run): array
    {
        if (($action['name'] ?? null) !== GatewayCatalog::PROPOSE || ! is_array($action['data'] ?? null)) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }

        return ['name' => GatewayCatalog::PROPOSE] + $this->catalog->addition((object) [
            'page_id' => $action['page_id'], 'block_id' => $action['block_id'], 'data' => (object) $action['data'],
        ], $run->context);
    }

    private function describe(AiChangeSet $set, ?array $current, array $change): array
    {
        $base = $set->base;
        $changed = $current === null || $base['revision'] !== $current['revision'];
        $pending = $set->status === AiChangeSet::PENDING;
        $applied = $set->status === AiChangeSet::APPLIED;
        $canRestore = $applied && $current !== null && $set->page_block_id
            && ($set->recovery['revision'] ?? null) === $current['revision']
            && is_int($set->recovery['shift'] ?? null) && $set->recovery['shift'] >= 0;
        $contacts = $pending && ! $changed && ($base['contacts'] ?? null) == ($current['contacts'] ?? null)
            ? ($current['contacts'] ?? null) : null;
        $version = [$set->id, $set->status, $set->page_block_id, $base['revision'], $current['revision'] ?? null, $change, $contacts];
        $changedBlocks = $pending && $changed && $current
            ? array_keys(array_diff_assoc($current['block_versions'], $base['block_versions'] ?? []))
            : [];

        return [
            'id' => $set->id, 'status' => $pending && $changed ? 'conflict' : $set->status,
            'version' => $pending || $canRestore ? hash_hmac('sha256', serialize($version), config('app.key')) : null,
            'can_rebase' => $pending && $changed && $current !== null && $base['schema'] === $current['schema'],
            'can_restore' => $canRestore,
            'contacts' => $contacts,
            'restore_blocked' => $applied && ! $canRestore ? ($set->recovery ? 'changed' : 'no_snapshot') : null,
            'page_id' => $change['page_id'], 'page_block_id' => $set->page_block_id,
            'base' => $base['view'], 'current' => $pending || $applied ? ($current['view'] ?? null) : null,
            'changed_blocks' => $changedBlocks,
            'changes' => [$change + ['position' => 1, 'status' => PageBlockStatus::Draft->value]],
        ];
    }

    /** @return array{int, int} ID черновика и точный сдвиг исходных позиций. */
    private function insertDraft(AiRun $run, array $change, array $contacts): array
    {
        // Публичные ресурсы пересобирает штатный редактор при последующей публикации.
        $pageId = $change['page_id'];
        $blocks = DB::table('page_blocks')->where('page_id', $pageId);
        $first = $blocks->min('order');
        $shift = $first === null ? 0 : max(0, 2 - (int) $first);
        if ($shift > 0) {
            $blocks->increment('order', $shift);
        }
        $block = PageBlock::create([
            'page_id' => $pageId, 'block_id' => $change['block_id'], 'data' => $change['data'] + $contacts,
            'status' => PageBlockStatus::Draft, 'order' => 1,
        ]);
        $this->log($run, $block, 'create');

        return [$block->id, $shift];
    }

    private function removeDraft(AiRun $run, AiChangeSet $set, array $change): void
    {
        $block = PageBlock::where('page_id', $change['page_id'])->where('block_id', $change['block_id'])
            ->where('status', PageBlockStatus::Draft)->lockForUpdate()->find($set->page_block_id);
        if (! $block || ! $block->delete()) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        if ($set->recovery['shift'] > 0) {
            DB::table('page_blocks')->where('page_id', $change['page_id'])->decrement('order', $set->recovery['shift']);
        }
        $this->log($run, $block, 'delete');
        $this->cleanup->schedule($block->id);
    }

    private function log(AiRun $run, PageBlock $block, string $action): void
    {
        ManagerLog::create([
            'manager_id' => $run->manager_id, 'action' => $action, 'entity_type' => 'page_block',
            'entity_id' => $block->id, 'ip' => request()->ip(),
            'data' => [
                'via' => 'assistant', 'via_editor' => true, 'run_id' => $run->id,
                'page_id' => $block->page_id, 'block_id' => $block->block_id,
            ],
        ]);
    }
}
