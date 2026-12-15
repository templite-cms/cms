<?php

namespace Templite\Cms\Services;

use DateTimeInterface;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use Templite\Cms\Models\Manager;

/** Дополнительное поле CMS без замены глобальной модели Sanctum в приложении. */
final class ManagerTokens
{
    public static function issue(
        Manager $manager,
        string $name,
        array $abilities,
        ?DateTimeInterface $expiresAt,
        ?array $ips,
    ): NewAccessToken {
        // Sanctum сначала создаёт токен без дополнительных полей. Публикуем обе записи атомарно.
        return $manager->getConnection()->transaction(function () use ($manager, $name, $abilities, $expiresAt, $ips) {
            $token = $manager->createToken($name, $abilities, $expiresAt);
            if ($ips) {
                self::setAllowedIps($token->accessToken, $ips);
                $token->accessToken->saveOrFail();
            }

            return $token;
        });
    }

    public static function allowedIps(PersonalAccessToken $token): array
    {
        return $token->mergeCasts(['allowed_ips' => 'array'])->allowed_ips ?? [];
    }

    public static function setAllowedIps(PersonalAccessToken $token, ?array $ips): void
    {
        $token->mergeCasts(['allowed_ips' => 'array'])->allowed_ips = $ips;
    }
}
