<?php

namespace Templite\Cms\Services\Ai\Tools;

trait PaginatesResults
{
    private function paginationSchema(): array
    {
        return [
            'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Для продолжения передай pagination.next_offset'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
        ];
    }

    private function paginationRules(): array
    {
        return ['offset' => 'sometimes|integer|min:0', 'limit' => 'sometimes|integer|min:1|max:100'];
    }

    private function pagination(int $total, int $offset, int $limit, int $returned): array
    {
        return [
            'total' => $total, 'offset' => $offset, 'limit' => $limit, 'returned' => $returned,
            'next_offset' => $returned > 0 && $offset + $returned < $total ? $offset + $returned : null,
        ];
    }
}
