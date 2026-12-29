<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Templite\Cms\Models\AiEditorOp;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\BlockPreset;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Ai\Gateway\AssistantProfile;
use Templite\Cms\Services\BlockRenderer;
use Templite\Cms\Services\CodeWriteLock;
use Throwable;

/** An editor-only redesign targets one page block. It never writes the shared source. */
final readonly class PageBlockDesign
{
    public function __construct(private CodeSource $source) {}

    public static function allowed(Manager $manager): bool
    {
        foreach (['pages.view', 'pages.edit', 'blocks.view', 'blocks.create', 'blocks.code', 'ai.apply_code'] as $permission) {
            if (! $manager->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /** Called under the run and command journal lock. */
    public function operation(Manager $manager, AiRun $run, array $args): array
    {
        $pageId = $run->context['editor']['page_id'] ?? null;
        if (! $pageId || $manager->id !== $run->manager_id || ! self::allowed($manager)
            || ! in_array(AssistantCatalog::DESIGN, $run->context['tools'] ?? [], true)
            || ! Page::whereKey($pageId)->exists()) {
            throw new ConnectionError('ACCESS_DENIED');
        }

        $id = $args['page_block_id'];
        $template = AssistantCatalog::designTemplate($args['template'], $args['style'], $args['fields'])
            ?? throw new ConnectionError('CODE_INVALID');
        if (! AssistantCatalog::validAssets((object) $args)) {
            throw new ConnectionError('CODE_INVALID');
        }
        $design = app(DesignAssets::class)->decorate($manager, $run, $args, $template);
        if (! $id) {
            // An explicit insertion follows the same add_block path as an existing type.
            $block = $this->persist($manager, $design);

            return ['op' => 'add_block', 'payload' => ['block_id' => $block->id, 'data' => $design['fields']]];
        }

        $item = PageBlock::where('page_id', $pageId)->lockForUpdate()->find($id);
        if (! $item) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        $existing = $this->editableSource($manager, $item);
        if ($existing) {
            // Generated copy cannot replace a structured image or link with a text field.
            $reserved = $existing['block']->fields()->whereIn('type', ['img', 'link'])->pluck('key')->flip()->all();
            foreach (array_intersect_key($design['fields'], $reserved) as $key => $value) {
                $alias = 'ai_'.substr($key, 0, 36);
                for ($i = 2; isset($reserved[$alias]) || isset($design['fields'][$alias]); $i++) {
                    $alias = 'ai_'.substr($key, 0, 36).'_'.$i;
                }
                $design['template'] = str_replace('{{'.$key.'}}', '{{'.$alias.'}}', $design['template']);
                $design['fields'][$alias] = $value;
                unset($design['fields'][$key]);
            }
        }

        return ['op' => 'redesign_block', 'payload' => [
            'page_block_id' => $item->id, 'original_block_id' => $item->block_id,
            'revision' => $this->revision($item), 'design' => $design,
            'source_revision' => $existing['revision'] ?? null,
        ]];
    }

    private function revision(PageBlock $item): string
    {
        return hash('sha256', serialize($item->getRawOriginal()));
    }

    /** The browser only supplies an operation id. Lock the type through commit, including rollback of files. */
    public function save(Manager $manager, int $itemId, int $opId, array $values, array $editIds = []): PageBlock
    {
        $original = PageBlock::findOrFail($itemId)->block_id;

        return CodeWriteLock::for('block', $original)->block(3, fn () => DB::transaction(function () use ($manager, $itemId, $opId, $values, $original, $editIds) {
            $op = AiEditorOp::where('manager_id', $manager->id)->where('target_type', 'page')
                ->where('status', AiEditorOp::APPLIED)->lockForUpdate()->findOrFail($opId);
            $payload = $op->op['payload'];
            abort_unless($op->op['op'] === 'redesign_block' && $payload['page_block_id'] === $itemId, 403);
            $item = PageBlock::where('page_id', $op->target_id)->lockForUpdate()->findOrFail($itemId);
            $tools = app(AssistantProfile::class)->context($manager, ['page_id' => $item->page_id])['tools'];
            abort_unless(in_array(AssistantCatalog::DESIGN, $tools, true), 403);
            if (isset($payload['saved_block_id']) && $payload['saved_block_id'] === $item->block_id) {
                return $item;
            }
            if ($payload['revision'] !== $this->revision($item)) {
                throw new ConnectionError('PAGE_CHANGED');
            }
            if ($editIds) {
                app(PageBlockEdits::class)->checkForSave($manager, $item, $editIds, $values);
            }
            $photo = $payload['design']['photo'] ?? '';
            if (str_starts_with($photo, 'media:')) {
                $run = AiRun::findOrFail($op->run_id);
                app(DesignAssets::class)->photo($manager, $run, $photo);
            }
            $existing = null;
            if (isset($payload['source_revision'])) {
                $existing = $this->editableSource($manager, $item);
                if ($original !== $item->block_id || ($existing && $existing['revision'] !== $payload['source_revision'])) {
                    throw new ConnectionError('PAGE_CHANGED');
                }
                if (! $existing && ! $item->block->pageBlocks()->whereKeyNot($itemId)->exists()) {
                    throw new ConnectionError('PAGE_CHANGED');
                }
            }
            $block = $this->persist($manager, $payload['design'], $existing);
            $fields = $payload['design']['fields'];
            $retained = $existing ? array_intersect_key($item->data ?? [], $block->fields()->pluck('key')->flip()->all()) : [];
            $values['data'] = array_intersect_key($values['data'] ?? [], $fields) + $fields + $retained;
            $item->update([
                'block_id' => $block->id, 'preset_id' => null, 'action_params' => [],
            ] + $values);
            $payload['saved_block_id'] = $block->id;
            $op->update(['op' => ['op' => 'redesign_block', 'payload' => $payload]]);

            return $item;
        }));
    }

    /** A reusable type must have no other consumers or custom behaviour to discard. */
    private function editableSource(Manager $manager, PageBlock $item): ?array
    {
        $block = Block::lockForUpdate()->findOrFail($item->block_id);
        if (! $manager->hasPermission('blocks.edit') || $block->source !== 'database'
            || $block->controller || $block->pageBlocks()->whereKeyNot($item->id)->lockForUpdate()->first()
            || $block->blockActions()->exists() || $block->libraries()->exists()
            || $block->fields()->whereNotIn('type', ['text', 'textfield', 'img', 'link'])->exists()
            || $block->fields()->whereNotNull('parent_id')->exists()
            || ! preg_match('/\A[a-z][a-z0-9_-]{0,119}\z/', $block->slug)) {
            return null;
        }
        $presets = $block->presets()->lockForUpdate()->get();
        if ($presets->contains(fn (BlockPreset $preset) => $preset->type !== 'local')) {
            return null;
        }
        $target = $this->source->target('block', ['target_id' => $block->id]);
        $before = $this->source->snapshot($target);
        if (! $before || trim($before['code']['script']) !== '') {
            return null;
        }
        $revision = hash('sha256', serialize([$before['revision'], $presets->toArray()]));

        return compact('block', 'target', 'before', 'revision');
    }

    private function syncTextFields(Block $block, array $fields): void
    {
        // Only automatically generated, text-only starter schemas can be replaced in full.
        $preserve = $block->fields()->whereIn('type', ['img', 'link'])->exists()
            || $block->presets()->get()->contains(fn (BlockPreset $preset) => ! $preset->is_default
                || ! in_array($preset->slug, ['default', 'ai-default-'.$block->id], true)
                || $preset->name !== 'Начальное наполнение');
        if (! $preserve) {
            $block->fields()->whereNotIn('key', array_keys($fields))->delete();
        }
        $order = $preserve ? (int) $block->fields()->max('order') : 0;
        foreach ($fields as $key => $value) {
            $field = $block->fields()->firstOrNew(['key' => $key]);
            if ($preserve && $field->exists) {
                continue;
            }
            $field->name ??= str_replace('_', ' ', ucfirst($key));
            $field->type = mb_strlen($value) > 90 ? 'textfield' : 'text';
            $field->order = ++$order;
            $field->save();
        }
        if ($preserve) {
            return;
        }
        if ($fields) {
            $slug = $block->presets()->value('slug') ?? 'ai-default-'.$block->id;
            $block->presets()->updateOrCreate(['slug' => $slug], [
                'name' => 'Начальное наполнение', 'type' => 'local', 'is_default' => true, 'data' => $fields,
            ]);
        } else {
            $block->presets()->delete();
        }
    }

    private function persist(Manager $manager, array $design, ?array $existing = null): Block
    {
        $target = $existing['target'] ?? $this->source->target('block', [
            'name' => $design['name'], 'slug' => 'ai-'.Str::lower(Str::random(12)),
        ]);
        $slug = $target['slug'];
        $before = $existing['before'] ?? $this->source->snapshot($target) ?? throw new ConnectionError('PAGE_CHANGED');
        $template = preg_replace_callback('/\{\{([a-z][a-z0-9_]*)\}\}/',
            static fn ($m) => "{{ \$fields['".$m[1]."'] ?? '' }}", $design['template']);
        $code = [
            'template' => '<div class="'.$slug.'">'.$template.'</div>',
            'style' => ($design['fonts'] ?? '').'.'.$slug." {\n".($design['base'] ?? '')."\n".$design['style']."\n}",
        ];
        try {
            $code = $this->source->changes($target, $code, $before['code']);
        } catch (ConnectionError $e) {
            if ($e->reason !== 'CODE_UNCHANGED' || ! $existing) {
                throw $e;
            }
            $code = [];
        }
        if (isset($code['style'])) {
            $css = app(BlockRenderer::class)->compileStylesFromString($code['style'], $slug);
            if (! $css || str_starts_with($css, '/* SCSS Error:')) {
                throw new ConnectionError('CODE_INVALID');
            }
        }
        $block = $existing['block'] ?? $this->source->create($target, $design['fields']);
        if ($existing) {
            $this->syncTextFields($block, $design['fields']);
        }
        if (! $code) {
            return $block;
        }
        $files = $this->source->filesOnDisk($target);
        $undo = fn () => $this->source->undoWrite($target, $files, $before['exists']);
        if (method_exists(DB::connection(), 'afterRollBack')) {
            DB::afterRollBack($undo);
            $this->source->write($manager, $target, $block->id, $code);
        } else {
            try {
                $this->source->write($manager, $target, $block->id, $code);
            } catch (Throwable $e) {
                $undo();
                throw $e;
            }
        }

        return $block;
    }
}
