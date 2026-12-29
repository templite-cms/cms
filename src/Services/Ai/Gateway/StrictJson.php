<?php

namespace Templite\Cms\Services\Ai\Gateway;

use stdClass;

/** json_decode оставляет последнее значение повторного ключа. Не допускаем неоднозначный JSON. */
final class StrictJson
{
    public static function object(string $raw, int $depth): ?stdClass
    {
        $value = json_decode($raw, false, $depth);
        if (! $value instanceof stdClass) {
            return null;
        }

        // Для валидного JSON число ключей до и после разбора должно совпадать.
        $count = preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|:/s', $raw);

        return $count === self::keys($value) ? $value : null;
    }

    private static function keys(mixed $value): int
    {
        if (! is_array($value) && ! $value instanceof stdClass) {
            return 0;
        }
        $count = $value instanceof stdClass ? count((array) $value) : 0;
        foreach ($value as $item) {
            $count += self::keys($item);
        }

        return $count;
    }
}
