<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\Page;
use Templite\Cms\Services\Ai\EditorContext;

class ListPagesTool implements Tool
{
    use ChecksManagerPermission, PaginatesResults;

    public function name(): string
    {
        return 'list_pages';
    }

    public function definition(): array
    {
        return ['type' => 'object', 'properties' => $this->paginationSchema()];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('pages.view')) {
            return $denied;
        }

        $input = validator($args, $this->paginationRules())->validate();
        $offset = (int) ($input['offset'] ?? 0);
        $limit = (int) ($input['limit'] ?? 20);
        $total = Page::count();
        $pages = Page::orderBy('id')->offset($offset)->limit($limit)->get(['id', 'title', 'url', 'status']);

        return [
            'pages' => $pages->toArray(),
            'pagination' => $this->pagination($total, $offset, $limit, $pages->count()),
        ];
    }
}
