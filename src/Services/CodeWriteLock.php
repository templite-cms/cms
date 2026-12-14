<?php

namespace Templite\Cms\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/** Сериализует сохранение одного объекта из редактора, ассистента и MCP. */
final class CodeWriteLock
{
    public static function for(string $type, int $id): Lock
    {
        return Cache::lock("cms:code:{$type}:{$id}", 180);
    }
}
