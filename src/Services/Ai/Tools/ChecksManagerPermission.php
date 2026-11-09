<?php

namespace Templite\Cms\Services\Ai\Tools;

/** Контроллер вызывается без HTTP middleware — право проверяет инструмент. */
trait ChecksManagerPermission
{
    protected function currentManager(): mixed
    {
        return auth()->user() ?? auth('manager')->user();
    }

    protected function denyWithoutPermission(string $permission): ?array
    {
        $manager = $this->currentManager();
        if ($manager && method_exists($manager, 'hasPermission') && $manager->hasPermission($permission)) {
            return null;
        }

        return ['error' => 'forbidden', 'message' => "Требуется право {$permission}."];
    }
}
