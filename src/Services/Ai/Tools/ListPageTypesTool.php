<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\PageType;
use Templite\Cms\Services\Ai\EditorContext;

class ListPageTypesTool implements Tool
{
    use ChecksManagerPermission, PaginatesResults;

    public function name(): string
    {
        return 'list_page_types';
    }

    public function definition(): array
    {
        return ['type' => 'object', 'properties' => $this->paginationSchema()];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('page_types.view')) {
            return $denied;
        }
        $input = validator($args, $this->paginationRules())->validate();
        $offset = (int) ($input['offset'] ?? 0);
        $limit = (int) ($input['limit'] ?? 20);
        $total = PageType::count();
        $items = PageType::orderBy('id')->offset($offset)->limit($limit)
            ->get(['id', 'slug', 'name', 'template_page_id as template_id']);

        return [
            'page_types' => $items->toArray(),
            'pagination' => $this->pagination($total, $offset, $limit, $items->count()),
        ];
    }
}
