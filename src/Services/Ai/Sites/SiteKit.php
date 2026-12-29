<?php

namespace Templite\Cms\Services\Ai\Sites;

use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\BlockPreset;
use Templite\Cms\Models\BlockType;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Changes\CodeSource;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Tools\AddBlockTool;
use Templite\Cms\Services\Ai\Tools\CreatePageTool;
use Templite\Cms\Services\BlockRenderer;
use Templite\Cms\Services\CodeWriteLock;

/** Three installed templates. Model text is never interpolated into template source. */
final readonly class SiteKit
{
    private const TYPES = [
        'header' => ['Шапка сайта', ['brand' => 'text', 'links' => 'array']],
        'content' => ['Содержание страницы', ['section' => 'text', 'heading' => 'text', 'lead' => 'textfield', 'details' => 'textfield', 'image' => 'img', 'alt' => 'text']],
        'footer' => ['Подвал сайта', ['brand' => 'text', 'note' => 'text']],
    ];

    public function __construct(private CodeSource $source) {}

    private function install(Manager $author, string $part, string $name, array $fields): array
    {
        $slug = 'ai-folio-'.$part;
        $block = Block::where('slug', $slug)->lockForUpdate()->first();
        $target = $this->source->target('block', ['slug' => $slug, 'name' => $name, 'target_id' => $block?->id]);
        $before = $this->source->snapshot($target) ?? throw new ConnectionError('REVIEW_CHANGED');
        $stub = dirname(__DIR__, 4).'/stubs/ai-site/'.$part;
        $code = ['template' => file_get_contents($stub.'.blade.php'), 'style' => file_get_contents($stub.'.scss'), 'script' => ''];
        if (! $block) {
            $code = $this->source->changes($target, $code, $before['code']);
            $block = $this->source->create($target, []);
            $order = 0;
            foreach ($fields as $key => $type) {
                $field = $block->fields()->create(['key' => $key, 'name' => ucfirst($key), 'type' => $type, 'order' => ++$order]);
                if ($type === 'array') {
                    foreach (['label', 'slug'] as $position => $child) {
                        $block->fields()->create(['parent_id' => $field->id, 'key' => $child, 'name' => ucfirst($child), 'type' => 'text', 'order' => $position + 1]);
                    }
                }
            }
            $files = $this->source->filesOnDisk($target);
            DB::afterRollBack(fn () => $this->source->undoWrite($target, $files, $before['exists']));
            CodeWriteLock::for('block', $block->id)->block(3, fn () => $this->source->write($author, $target, $block->id, $code));
            $target = $this->source->target('block', ['target_id' => $block->id]);
        } elseif ($before['code'] !== $code || $block->rootFields()->pluck('type', 'key')->all() != $fields) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        $snapshot = $this->source->snapshot($target) ?? throw new ConnectionError('REVIEW_CHANGED');

        return ['block_id' => $block->id, 'revision' => $snapshot['revision']];
    }

    private function shared(array $plan): array
    {
        return [
            'header' => ['brand' => $plan['brand'], 'links' => array_map(
                fn ($page) => ['label' => $page['title'], 'slug' => substr($page['url'], 1)], $plan['pages']
            )],
            'footer' => ['brand' => $plan['brand'], 'note' => $plan['footer']],
        ];
    }

    public function prepare(Manager $author, AiChangeSet $set): array
    {
        if (! BlockType::orderBy('id')->lockForUpdate()->first()) {
            if (! $author->hasPermission('block_types.create')) {
                throw new ConnectionError('NO_BLOCK_CATEGORY');
            }
            BlockType::firstOrCreate(['slug' => 'ai-site'], ['name' => 'Блоки сайта']);
        }
        $kit = [];
        foreach (self::TYPES as $key => [$name, $fields]) {
            $kit[$key] = $this->install($author, $key, $name, $fields);
        }
        foreach ($this->shared($set->base) as $key => $data) {
            $preset = BlockPreset::create([
                'block_id' => $kit[$key]['block_id'], 'name' => $set->base['brand'].' · '.self::TYPES[$key][0],
                'slug' => 'site-'.$set->id.'-'.$key, 'type' => 'global', 'data' => $data,
            ]);
            $kit[$key]['preset_id'] = $preset->id;
        }

        return $kit;
    }

    public function intact(AiChangeSet $set): bool
    {
        $shared = $this->shared($set->base);
        foreach ($set->changes['kit'] ?? [] as $part => $meta) {
            $block = Block::lockForUpdate()->find($meta['block_id']);
            if (! $block || $block->controller || $block->actions()->exists() || $block->libraries()->exists()) {
                return false;
            }
            $target = $this->source->target('block', ['target_id' => $block->id]);
            if (($this->source->snapshot($target)['revision'] ?? null) !== $meta['revision']) {
                return false;
            }
            if (isset($shared[$part])) {
                $preset = $block->presets()->where('type', 'global')->lockForUpdate()->find($meta['preset_id']);
                if (! $preset || $preset->data != $shared[$part]) {
                    return false;
                }
                if ($part === 'header') {
                    $html = app(BlockRenderer::class)->render($block, $preset->data, [], null, []);
                    preg_match_all('~<a\s+href="([^"]*)"~', $html, $matches);
                    if ($matches[1] !== array_column($set->base['pages'], 'url')) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    public function create(array $kit, array $entry, array $copy): array
    {
        $result = app(CreatePageTool::class)->execute(['title' => $entry['title'], 'alias' => substr($entry['url'], 1)], null);
        $page = Page::find($result['page_id'] ?? null);
        if (! $page || $page->url !== $entry['url'] || $page->status !== 0) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        $ids = [];
        foreach (array_keys(self::TYPES) as $part) {
            $meta = $kit[$part];
            $args = ['page_id' => $page->id, 'block_id' => $meta['block_id']];
            if ($part === 'content') {
                $args['data'] = ['section' => $entry['title']] + $copy;
            } else {
                $args['preset_id'] = $meta['preset_id'];
            }
            $result = app(AddBlockTool::class)->execute($args, null);
            $ids[$part] = $result['page_block_id'] ?? throw new ConnectionError('PAGE_CHANGED');
        }
        $record = ['page_id' => $page->id, 'blocks' => $ids];
        $snapshot = $this->snapshot($record);

        return $record + ['structure' => $snapshot['structure'], 'original' => $snapshot['data']];
    }

    /** Keep editable copy separate. Other changes require a fresh structural review. */
    public function snapshot(array $record): ?array
    {
        $page = Page::lockForUpdate()->find($record['page_id']);
        if (! $page) {
            return null;
        }
        $attributes = $page->getRawOriginal();
        unset($attributes['updated_at'], $attributes['views'], $attributes['screenshot_id'], $attributes['status']);
        $structure = [$attributes];
        $data = null;
        foreach (PageBlock::where('page_id', $page->id)->orderBy('order')->orderBy('id')->lockForUpdate()->get() as $item) {
            $row = $item->getRawOriginal();
            if ($item->id === $record['blocks']['content']) {
                $data = $item->data;
                unset($row['data'], $row['updated_at']);
            }
            $structure[] = $row;
        }

        return [
            'structure' => hash('sha256', serialize($structure)), 'data' => $data,
            'status' => $page->status, 'url' => $page->url,
        ];
    }
}
