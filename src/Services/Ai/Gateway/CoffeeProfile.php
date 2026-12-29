<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\CmsConfig;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Services\Ai\Changes\LocalContacts;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;

final readonly class CoffeeProfile
{
    public const PROMPT = 'Предложи первый экран кофейни с коротким заголовком.';

    public const SLUG = 'coffee-intro';

    public function __construct(private GatewayCatalog $catalog) {}

    /** Содержимое страницы участвует только в локальной проверке версии. */
    public function snapshot(Manager $manager, int $pageId, bool $lock = false): array
    {
        return $this->inspect($manager, $pageId, $lock)['context'];
    }

    /** Для локального сравнения. Названия страниц и блоков не входят в контекст генерации. */
    public function comparison(Manager $manager, int $pageId, bool $lock = false): array
    {
        $state = $this->inspect($manager, $pageId, $lock);
        $blocks = $state['blocks']->load('block:id,name');

        return [
            'revision' => $state['context']['revision'],
            'schema' => $state['schema'],
            'contacts' => LocalContacts::markers($blocks, $state['fields'], $state['block']->id),
            'block_versions' => $blocks->mapWithKeys(fn ($item) => [
                $item->id => hash('sha256', serialize($item->getAttributes())),
            ])->all(),
            'view' => [
                'title' => $state['page']->title,
                'block_name' => $state['block']->name,
                'blocks' => $blocks->map(fn ($item) => [
                    'id' => $item->id, 'name' => $item->block?->name, 'status' => $item->status->value,
                ])->all(),
            ],
        ];
    }

    private function inspect(Manager $manager, int $pageId, bool $lock): array
    {
        // У воркера между шагами может остаться старое значение из кеша CmsConfig.
        $enabled = CmsConfig::where('key', 'ai.enabled')->value('value');
        $tools = $this->catalog->available($manager);
        if (! filter_var($enabled, FILTER_VALIDATE_BOOLEAN) || $tools !== array_keys(GatewayCatalog::PARAMETERS)) {
            throw new ConnectionError('ACCESS_DENIED');
        }

        $page = Page::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($pageId)
            ?? throw new ConnectionError('PAGE_CHANGED');
        $block = Block::where('slug', self::SLUG)->when($lock, fn ($q) => $q->lockForUpdate())->first()
            ?? throw new ConnectionError('NO_COFFEE_BLOCK');
        $fields = $block->fields()->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $titles = $fields->whereNull('parent_id')->whereStrict('key', 'text');
        if ($titles->count() !== 1 || ! in_array($titles->first()->type, ['text', 'textfield'], true)) {
            throw new ConnectionError('NO_COFFEE_BLOCK');
        }

        $blocks = $page->pageBlocks()->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $schema = hash('sha256', serialize([$block->getAttributes(), $fields->map->getAttributes()->all()]));
        $revision = hash('sha256', serialize([
            $page->getAttributes(), $blocks->map->getAttributes()->all(),
            $block->getAttributes(), $fields->map->getAttributes()->all(),
        ]));

        $context = [
            'installation' => AccountApi::installation(), 'catalog_version' => GatewayCatalog::VERSION,
            'profile' => self::SLUG, 'tools' => $tools, 'page_id' => $pageId,
            'block_id' => (int) $block->id, 'revision' => $revision,
        ];

        return compact('context', 'schema', 'page', 'block', 'blocks', 'fields');
    }

    public static function checkContract(array $context): void
    {
        if (($context['installation'] ?? null) !== AccountApi::installation()) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        if (($context['catalog_version'] ?? null) !== GatewayCatalog::VERSION
            || ($context['profile'] ?? null) !== self::SLUG
            || ($context['tools'] ?? null) !== array_keys(GatewayCatalog::PARAMETERS)) {
            throw new ConnectionError('UNSUPPORTED_VERSION');
        }
        if (! is_int($context['page_id'] ?? null) || $context['page_id'] < 1
            || ! is_int($context['block_id'] ?? null) || $context['block_id'] < 1) {
            throw new ConnectionError('PAGE_CHANGED');
        }
    }

    public function verify(Manager $manager, array $context, int $pageId, bool $lock = false): array
    {
        self::checkContract($context);
        if ($context['page_id'] !== $pageId) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        $current = $this->snapshot($manager, $pageId, $lock);
        if (($context['revision'] ?? null) !== $current['revision'] || ($context['block_id'] ?? null) !== $current['block_id']) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        return $current;
    }

    public function canAccess(Manager $manager, AiRun $run, bool $lock = false): bool
    {
        $this->verify($manager, $run->context ?? [], (int) ($run->context['page_id'] ?? 0), $lock);

        return true;
    }

    public static function messages(?string $command = null, ?array $result = null): array
    {
        $messages = [['role' => 'user', 'text' => self::PROMPT]];
        if ($command !== null) {
            $messages[] = ['role' => 'assistant', 'call' => [
                'command_id' => $command, 'name' => GatewayCatalog::READ, 'arguments' => (object) [],
            ]];
            $messages[] = ['role' => 'tool', 'command_id' => $command, 'data' => $result];
        }

        return $messages;
    }
}
