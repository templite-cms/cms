<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\PageBlockController;
use Templite\Cms\Models\Page;
use Templite\Cms\Services\Ai\EditorContext;

class ReorderPageBlocksTool implements Tool
{
    use ChecksManagerPermission;

    public function name(): string
    {
        return 'reorder_page_blocks';
    }

    public function definition(): array
    {
        return ['type' => 'object', 'properties' => [
            'page_id' => ['type' => 'integer'],
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer', 'description' => 'page_block_id из get_page'],
                'order' => ['type' => 'integer', 'minimum' => 0],
            ], 'required' => ['id', 'order']]],
        ], 'required' => ['page_id', 'items']];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('pages.edit')) {
            return $denied;
        }
        validator($args, ['page_id' => 'required|integer'])->validate();
        $pageId = (int) $args['page_id'];
        if (! Page::whereKey($pageId)->exists()) {
            return ['error' => 'page_not_found'];
        }
        $request = Request::create("/api/cms/pages/{$pageId}/blocks/reorder", 'PUT', ['items' => $args['items'] ?? null]);
        $request->setUserResolver(fn () => $this->currentManager());
        app(PageBlockController::class)->reorder($request, $pageId);

        return ['status' => 'saved', 'page_id' => $pageId];
    }
}
