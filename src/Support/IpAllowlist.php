<?php

namespace Templite\Cms\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Symfony\Component\HttpFoundation\IpUtils;

final class IpAllowlist implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
            $fail('Укажите до 100 IP-адресов или подсетей одним списком.');
            return;
        }

        foreach ($value as $index => $entry) {
            if (!is_string($entry) || !self::validEntry($entry)) {
                $fail('Проверьте адрес №'.($index + 1).'. Нужен IP-адрес или подсеть в формате CIDR.');
                return;
            }
        }
    }

    private static function validEntry(string $entry): bool
    {
        $parts = explode('/', $entry, 2);
        if (!filter_var($parts[0], FILTER_VALIDATE_IP)) {
            return false;
        }

        return !isset($parts[1]) || (preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1])
            && (int) $parts[1] <= (str_contains($parts[0], ':') ? 128 : 32));
    }

    public static function allows(?array $entries, ?string $ip): bool
    {
        return !$entries || (filter_var($ip, FILTER_VALIDATE_IP) && IpUtils::checkIp($ip, $entries));
    }
}
