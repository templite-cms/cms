<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\DB;
use Templite\Cms\Enums\PageBlockStatus;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\BlockCodeVersion;
use Templite\Cms\Models\CmsConfig;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\ActionChannel;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Ai\Gateway\StrictJson;
use Templite\Cms\Services\CodeWriteLock;
use Throwable;

final readonly class CodeChanges
{
    public function __construct(private CodeSource $source) {}

    /** Called under CommandJournal's transaction. The SSE event contains no source code. */
    public function record(Manager $manager, AiRun $run, array $call): array
    {
        $name = $call['function']['name'];
        $kind = AssistantCatalog::PROPOSALS[$name] ?? null;
        $input = StrictJson::object($call['function']['arguments'], 8);
        if (! $kind || ! $input || ! AssistantCatalog::valid($name, $input)
            || $manager->id !== $run->manager_id || ($run->context['profile'] ?? null) !== 'assistant'
            || ! in_array($name, $run->context['tools'] ?? [], true)) {
            throw new ConnectionError('GRANT_DENIED');
        }
        $args = json_decode($call['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);
        if ($name === 'restore_block_code_version') {
            $version = BlockCodeVersion::where('block_id', $args['block_id'])->lockForUpdate()->find($args['version_id'])
                ?? throw new ConnectionError('REVIEW_CHANGED');
            $args = ['target_id' => $version->block_id, 'template' => (string) $version->template,
                'style' => (string) $version->style, 'script' => (string) $version->script];
        }
        $target = $this->source->target($kind, $args);
        $this->authorize($manager, $target, false);
        $before = $this->source->snapshot($target) ?? throw new ConnectionError('REVIEW_CHANGED');
        $editor = EditorTransfer::identify($run, $kind, $target['id']);
        $current = $editor ? (EditorTransfer::draft($run)['code'] + $before['code']) : $before['code'];
        $code = $this->source->changes($target, $args, $current);
        if ($code && config('templite-ai.isolation') && empty(app(IsolatedTools::class)->inspect($code + $current, true)['ok'])) {
            throw new ConnectionError('CODE_INVALID');
        }
        $before['code'] = array_intersect_key($before['code'], $code);
        $set = AiChangeSet::create([
            'run_id' => $run->id, 'command_id' => $call['id'], 'status' => AiChangeSet::PENDING,
            'base' => ['kind' => 'code', 'tool' => $name, 'target' => $target, 'before' => $before,
                'editor' => $editor],
            'changes' => [['code' => $code, 'fields' => $args['fields'] ?? []]],
        ]);

        return ['kind' => 'code', 'change_set_id' => $set->id, 'entity' => $kind, 'name' => $target['name']];
    }

    private function authorize(Manager $manager, array $target, bool $write): void
    {
        if (! in_array('propose_'.$target['kind'].'_code', config('templite-ai.assistant_tools', []), true)) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        $resource = $target['kind'].'s.';
        $required = ['ai.use', $resource.'view', $resource.'code', $resource.($target['id'] ? 'edit' : 'create')];
        if (isset($target['page_id'])) {
            $required[] = 'pages.view';
            $required[] = 'pages.edit';
        }
        if ($write) {
            $required[] = 'ai.apply_code';
        }
        if (! $manager->is_active || ! filter_var(CmsConfig::where('key', 'ai.enabled')->value('value'), FILTER_VALIDATE_BOOLEAN)) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        foreach ($required as $permission) {
            if (! $manager->hasPermission($permission)) {
                throw new ConnectionError('ACCESS_DENIED');
            }
        }
    }

    public function review(Manager $author, int $id, ?string $decision, ?string $version): array
    {
        $lock = null;
        $backup = null;
        try {
            return DB::transaction(function () use ($author, $id, $decision, $version, &$lock, &$backup) {
                $manager = Manager::lockForUpdate()->findOrFail($author->id);
                $set = AiChangeSet::lockForUpdate()->findOrFail($id);
                $run = $set->run()->where('manager_id', $manager->id)->lockForUpdate()->firstOrFail();
                abort_unless($run->connection_id && $run->session()->where('manager_id', $manager->id)->exists()
                    && ($run->context['profile'] ?? null) === 'assistant' && $set->base['kind'] === 'code', 404);
                if ($run->status !== AiRun::COMPLETED || $run->cancel_requested_at) {
                    throw new ConnectionError('REVIEW_UNAVAILABLE');
                }
                if (isset($set->base['tool']) && ! in_array($set->base['tool'], config('templite-ai.assistant_tools', []), true)) {
                    throw new ConnectionError('ACCESS_DENIED');
                }
                $target = $set->base['target'];
                $this->authorize($manager, $target, in_array($decision, ['apply', 'restore', 'stage'], true));
                if ($target['id']) {
                    $lock = CodeWriteLock::for($target['kind'], $target['id']);
                    if (! $lock->get()) {
                        throw new ConnectionError('REVIEW_CHANGED');
                    }
                }
                if ($set->status === AiChangeSet::STAGED && $decision === 'stage') {
                    return EditorTransfer::receipt($set);
                }
                $view = $this->describe($manager, $set);
                $replay = ['apply' => AiChangeSet::APPLIED, 'restore' => AiChangeSet::RESTORED, 'discard' => AiChangeSet::DISCARDED];
                if ($decision === null || ($replay[$decision] ?? null) === $set->status) {
                    return $view;
                }
                if (! $view['version'] || ! hash_equals($view['version'], (string) $version)) {
                    throw new ConnectionError('REVIEW_CHANGED');
                }
                if ($decision === 'discard' && $set->status === AiChangeSet::PENDING) {
                    $set->update(['status' => AiChangeSet::DISCARDED]);

                    return $this->describe($manager, $set);
                }

                if ($decision === 'stage' && $view['status'] === AiChangeSet::PENDING) {
                    return EditorTransfer::stage($run, $set);
                }
                if ($decision === 'apply' && isset($set->base['editor'])) {
                    throw new ConnectionError('REVIEW_CHANGED');
                }
                $change = $set->changes[0];
                if ($decision === 'apply' && $view['status'] === AiChangeSet::PENDING) {
                    $code = $this->source->changes($target, $change['code'], $set->base['before']['code']);
                    $entityId = $target['id'];
                    if (! $entityId) {
                        $entityId = $this->source->create($target, $change['fields'])->id;
                    }
                    $set->status = AiChangeSet::APPLIED;
                } elseif ($decision === 'restore' && $view['can_restore']) {
                    $entityId = $target['id'];
                    $code = $set->base['before']['code'];
                    $set->status = AiChangeSet::RESTORED;
                } else {
                    throw new ConnectionError('REVIEW_CHANGED');
                }

                $backup = [$target, $this->source->filesOnDisk($target), $decision === 'restore' || $set->base['before']['exists']];
                $channel = app(ActionChannel::class);
                $channel->enter(ActionChannel::ASSISTANT, $run->id);
                try {
                    if ($code) {
                        $this->source->write($manager, $target, $entityId, $code);
                    }
                } finally {
                    $channel->leave();
                }
                if (isset($target['page_id'])) {
                    $pageId = $target['page_id'];
                    $block = PageBlock::create([
                        'page_id' => $pageId, 'block_id' => $entityId, 'data' => $change['fields'],
                        'order' => 1 + (int) PageBlock::where('page_id', $pageId)->max('order'),
                        'status' => PageBlockStatus::Draft,
                    ]);
                    $set->page_block_id = $block->id;
                }
                $after = $this->source->snapshot(['id' => $entityId] + $target);
                if (! $after || array_diff_assoc($code, $after['code'])) {
                    throw new ConnectionError('REVIEW_CHANGED');
                }
                $set->recovery = ['entity_id' => $entityId, 'revision' => $after['revision']];
                $set->save();

                return $this->describe($manager, $set);
            });
        } catch (Throwable $e) {
            if ($backup !== null) {
                $this->source->undoWrite(...$backup);
            }
            throw $e;
        } finally {
            $lock?->release();
        }
    }

    private function describe(Manager $manager, AiChangeSet $set): array
    {
        $target = $set->base['target'];
        $before = $set->base['before'];
        $code = $set->changes[0]['code'];
        $pending = $set->status === AiChangeSet::PENDING;
        $current = $this->source->snapshot(['id' => $set->recovery['entity_id'] ?? $target['id']] + $target);
        $changed = $before['revision'] !== ($current['revision'] ?? null);
        $canRestore = $set->status === AiChangeSet::APPLIED && $target['id'] && $current
            && $current['revision'] === ($set->recovery['revision'] ?? null);
        $version = [$set->id, $set->status, $before['revision'], $current['revision'] ?? null, $set->changes];

        return [
            'id' => $set->id, 'kind' => 'code', 'target' => $target, 'editor' => $set->base['editor'] ?? null,
            'entity_id' => $set->recovery['entity_id'] ?? $target['id'],
            'status' => $pending && $changed ? 'conflict' : $set->status,
            'version' => $pending || $canRestore ? hash_hmac('sha256', serialize($version), config('app.key')) : null,
            'can_apply' => $manager->hasPermission('ai.apply_code'), 'can_restore' => $canRestore,
            'before' => array_intersect_key($before['code'], $code), 'after' => $code,
            'fields' => $set->changes[0]['fields'], 'page_title' => $before['page_title'],
            'page_block_id' => $set->page_block_id,
        ];
    }
}
