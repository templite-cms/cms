<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\EditorContext;

class GetPageBlockTool implements Tool
{
    use ChecksManagerPermission;

    public function name(): string
    {
        return 'get_page_block';
    }

    public function definition(): array
    {
        return ['type' => 'object', 'properties' => [
            'page_block_id' => ['type' => 'integer'], 'with_data' => ['type' => 'boolean', 'default' => true],
        ], 'required' => ['page_block_id']];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('pages.view')) {
            return $denied;
        }
        $input = validator($args, ['page_block_id' => 'required|integer', 'with_data' => 'sometimes|boolean'])->validate();
        $pb = PageBlock::find((int) $input['page_block_id']);
        if (! $pb) {
            return ['error' => 'page_block_not_found'];
        }
        $read = app(GetPageTool::class)->execute([
            'page_id' => $pb->page_id, 'page_block_id' => $pb->id, 'with_data' => $input['with_data'] ?? true, 'limit' => 1,
        ], $ctx);
        if (isset($read['error'])) {
            return $read;
        }
        if (empty($read['blocks'])) {
            return ['error' => 'page_block_not_found'];
        }

        return ['page' => $read['page'], 'page_block' => $read['blocks'][0], 'live' => $read['live']];
    }
}
