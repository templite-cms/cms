<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\PageController;
use Templite\Cms\Services\Ai\EditorContext;

class CreatePageTool implements Tool
{
    use WritesPageProperties;

    public function name(): string
    {
        return 'create_page';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                ...$this->pageProperties(),
                'parent_id' => ['type' => 'integer'],
            ],
            'required' => ['title', 'alias'],
        ];
    }

    public function execute(array $args, ?EditorContext $ctx, string $channel = ToolCatalog::CHANNEL_ASSISTANT): array
    {
        if ($denied = $this->denyWithoutPermission('pages.create')) {
            return $denied;
        }
        $metadata = $this->importMetadata($args);
        if ($metadata && ($denied = $this->denyWithoutPermission('settings.edit'))) {
            return $denied;
        }
        $args = $this->forPageChannel($args, $channel);
        $payload = $this->pagePayload($args) + [
            'parent_id' => $args['parent_id'] ?? null,
            'status' => $channel === ToolCatalog::CHANNEL_MCP ? 1 : 0,
        ];
        $request = Request::create('/api/cms/pages', 'POST', $payload);
        $request->setUserResolver(fn () => $this->currentManager());

        $response = app(PageController::class)->store($request, $metadata);
        $payload = $response->getData(true);

        if (($payload['success'] ?? false) !== true) {
            return ['error' => 'create_failed', 'details' => $payload];
        }

        $page = $payload['data'] ?? [];

        return [
            'page_id' => $page['id'] ?? null,
            'url' => $page['url'] ?? null,
            // Заголовок и id едут вместе с адресом: в чате из голой ссылки
            // «Открыть страницу» не понять, какая из созданных страниц имеется
            // в виду, а по id панель собирает ещё и ссылку в редактор.
            'navigate' => [
                'page_id' => $page['id'] ?? null,
                'title' => $page['title'] ?? ($args['title'] ?? ''),
                'url' => $page['url'] ?? null,
            ],
        ];
    }
}
