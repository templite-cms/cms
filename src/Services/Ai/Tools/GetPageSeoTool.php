<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Services\Ai\EditorContext;

class GetPageSeoTool implements Tool
{
    public function name(): string
    {
        return 'get_page_seo';
    }

    public function definition(): array
    {
        return ['type' => 'object', 'properties' => ['page_id' => ['type' => 'integer']], 'required' => ['page_id']];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        $read = app(GetPageTool::class)->execute(['page_id' => $args['page_id'] ?? null, 'with_blocks' => false], $ctx);
        if (isset($read['error'])) {
            return $read;
        }
        $page = $read['page'];

        return ['page_id' => $page['id'], 'seo_data' => $page['seo_data'] ?? null,
            'social_data' => $page['social_data'] ?? null, 'img' => $page['img'] ?? null, 'live' => $read['live']];
    }
}
