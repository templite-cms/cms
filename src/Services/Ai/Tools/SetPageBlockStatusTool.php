<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\PageBlockController;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\EditorContext;

class SetPageBlockStatusTool implements Tool
{
    use ChecksManagerPermission;

    public function name(): string
    {
        return 'set_page_block_status';
    }

    public function definition(): array
    {
        return ['type' => 'object', 'properties' => [
            'page_block_id' => ['type' => 'integer'],
            'status' => ['type' => 'string', 'enum' => ['published', 'draft', 'hidden']],
        ], 'required' => ['page_block_id', 'status']];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('pages.edit')) {
            return $denied;
        }
        validator($args, ['page_block_id' => 'required|integer', 'status' => 'required|string|in:published,draft,hidden'])->validate();
        $id = (int) $args['page_block_id'];
        if (! PageBlock::find($id)) {
            return ['error' => 'page_block_not_found'];
        }
        $request = Request::create("/api/cms/page-blocks/{$id}", 'PUT', ['status' => $args['status'] ?? null]);
        $request->setUserResolver(fn () => $this->currentManager());
        app(PageBlockController::class)->update($request, $id);

        return ['status' => 'saved', 'page_block_id' => $id, 'block_status' => PageBlock::findOrFail($id)->status->value];
    }
}
