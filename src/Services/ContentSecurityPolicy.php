<?php

namespace Templite\Cms\Services;

use Illuminate\Validation\ValidationException;
use Templite\Cms\Models\CmsConfig;

/** Add explicit sources to the project's CSP without accepting raw header fragments. */
final class ContentSecurityPolicy
{
    public const KEY = 'public_csp';

    private const EMPTY = ['services' => [], 'sources' => []];

    private const FIELDS = [
        'script-src' => 'Скрипты',
        'connect-src' => 'Сетевые запросы',
        'img-src' => 'Изображения',
        'frame-src' => 'Встроенные страницы',
        'style-src' => 'Стили',
        'font-src' => 'Шрифты',
    ];

    private const GOOGLE_ANALYTICS = [
        'script-src' => ['https://www.googletagmanager.com'],
        'img-src' => ['https://www.googletagmanager.com', 'https://*.google-analytics.com'],
        'connect-src' => ['https://www.googletagmanager.com', 'https://*.google-analytics.com', 'https://*.google.com'],
    ];

    private const RESTRICTED_FIELDS = [
        'child-src' => 'Дочерние ресурсы',
        'frame-ancestors' => 'Встраивание сайта',
    ];

    // https://yandex.ru/support/metrica/ru/code/install-counter-csp
    private const YANDEX = [
        'https://mc.yandex.ru', 'https://mc.yandex.com', 'https://mc.webvisor.com', 'https://mc.webvisor.org',
    ];
    private const WEBVISOR_PARENTS = [
        'https://metrika.yandex.ru', 'https://metrica.yandex.ru', 'https://analytics.yandex.ru',
        'https://metr.yandex.ru', 'https://metrika.ya.ru', 'https://metrica.ya.ru',
        'https://metrica.yandex.com', 'https://metrika.yandex.com',
    ];

    // VK Ads uses the Top.Mail.Ru counter. https://top.mail.ru/help/ru/code/csp
    private const MAIL = ['https://top-fwz1.mail.ru', 'https://privacy-cs.mail.ru', 'https://mytopf.com'];
    private const COUNTERS = [
        'https://cloud.roistat.com', 'https://cllctr.roistat.com', 'https://mod.calltouch.ru', ...self::MAIL,
    ];

    private const ANALYTICS = [
        'script-src' => [
            'https://mc.yandex.ru', 'https://yastatic.net', ...self::GOOGLE_ANALYTICS['script-src'], ...self::COUNTERS,
        ],
        'connect-src' => [
            ...self::YANDEX, 'wss://mc.yandex.ru', 'wss://mc.yandex.com', 'wss://mc.webvisor.com', 'wss://mc.webvisor.org',
            ...self::GOOGLE_ANALYTICS['connect-src'], ...self::COUNTERS,
        ],
        'img-src' => [
            ...self::YANDEX, ...self::GOOGLE_ANALYTICS['img-src'], ...self::COUNTERS,
            'https://ad.mail.ru', 'https://counter.yadro.ru',
        ],
        'style-src' => ['https://cloud.roistat.com'],
        'child-src' => ['blob:', 'https://mc.yandex.ru'],
        'frame-src' => ['blob:', 'https://mc.yandex.ru', 'https://www.googletagmanager.com', ...self::MAIL],
        'frame-ancestors' => self::WEBVISOR_PARENTS,
    ];

    private const GOOGLE_FONTS = [
        'style-src' => ['https://fonts.googleapis.com'],
        'font-src' => ['https://fonts.gstatic.com'],
    ];

    // Expand earlier choices on read, without granting any new permissions.
    private const LEGACY_SERVICES = [
        'yandex_metrika' => [
            'script-src' => ['https://mc.yandex.ru'],
            'img-src' => ['https://mc.yandex.ru'],
            'connect-src' => ['https://mc.yandex.ru'],
            'frame-src' => ['https://mc.yandex.ru'],
        ],
        'google_analytics' => self::GOOGLE_ANALYTICS,
        'analytics' => self::ANALYTICS,
        'google_fonts' => self::GOOGLE_FONTS,
    ];

    public static function settings(): array
    {
        [$selection, $header] = self::current();
        $restricted = [];
        foreach (self::ANALYTICS as $field => $entries) {
            foreach ($entries as $entry) {
                if (isset(self::RESTRICTED_FIELDS[$field]) || !str_starts_with($entry, 'https://') || str_contains($entry, '*')) {
                    $restricted[$entry][] = $field;
                }
            }
        }

        return [
            'enabled' => (bool) config('cms.security_headers.enabled'),
            'restrictedFields' => self::RESTRICTED_FIELDS,
            'restrictedSources' => $restricted,
            'fields' => self::FIELDS,
            'selection' => $selection,
            'header' => $header,
        ];
    }

    public static function header(): string
    {
        return self::current()[1];
    }

    private static function current(): array
    {
        // Imported settings and older database records must pass the same checks as API input.
        try {
            return self::validate(CmsConfig::getValue(self::KEY, self::EMPTY));
        } catch (ValidationException) {
            // Invalid imported data must not loosen the policy or prevent rendering.
            return [self::EMPTY, self::build(self::EMPTY)];
        }
    }

    /** Only cms:install seeds a new policy. An explicitly empty selection is intentional. */
    public static function installDefaults(): bool
    {
        $defaults = array_merge_recursive(self::ANALYTICS, self::GOOGLE_FONTS);
        $setting = CmsConfig::firstOrCreate(['key' => self::KEY], self::attributes([
            'services' => [], 'sources' => $defaults,
        ]));
        if ($setting->wasRecentlyCreated) {
            CmsConfig::clearCache();
        }

        return $setting->wasRecentlyCreated;
    }

    public static function save(mixed $value): void
    {
        CmsConfig::updateOrCreate(['key' => self::KEY], self::attributes($value));
        CmsConfig::clearCache();
    }

    private static function attributes(mixed $value): array
    {
        [$selection] = self::validate($value);

        return [
            'group' => 'security',
            'type' => 'json',
            'label' => 'Источники контента (CSP)',
            'value' => json_encode($selection, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }

    private static function invalid(string $message, string $field = ''): never
    {
        throw ValidationException::withMessages(['values.'.self::KEY.$field => $message]);
    }

    /** @return array{array{services: list<string>, sources: array}, string} */
    private static function validate(mixed $value): array
    {
        if (!is_array($value) || array_diff_key($value, self::EMPTY)
            || !is_array($value['services'] ?? null) || !array_is_list($value['services'])
            || !is_array($value['sources'] ?? null) || array_diff_key($value['sources'], self::FIELDS + self::RESTRICTED_FIELDS)) {
            self::invalid('Проверьте список сервисов и типы источников CSP.');
        }

        $services = [];
        foreach ($value['services'] as $name) {
            if (!is_string($name) || !isset(self::LEGACY_SERVICES[$name])) {
                self::invalid('Неизвестный сервис CSP.');
            }
            $services[$name] = true;
        }

        $sources = [];
        foreach (array_keys($services) as $name) {
            $sources = array_merge_recursive($sources, self::LEGACY_SERVICES[$name]);
        }
        foreach ($value['sources'] as $field => $entries) {
            // Former service entries did not count against the 50 custom sources limit.
            $defaults = array_merge(self::ANALYTICS[$field] ?? [], self::GOOGLE_FONTS[$field] ?? []);
            if (!is_array($entries) || !array_is_list($entries) || count($entries) > 50 + count($defaults)) {
                self::invalid('Укажите до 50 своих источников для каждого типа.', '.sources.'.$field);
            }
            foreach ($entries as $entry) {
                if (!is_string($entry) || strlen($entry) > 270) {
                    self::invalid('Проверьте длину и формат источника.', '.sources.'.$field);
                }

                // Special schemes, wildcards and embedding permissions are limited to exact built-in pairs.
                if (in_array($entry, self::ANALYTICS[$field] ?? [], true)) {
                    $sources[$field][] = $entry;
                    continue;
                }
                if (isset(self::RESTRICTED_FIELDS[$field])) {
                    self::invalid('Этот тип разрешён только для адресов Яндекс Метрики.', '.sources.'.$field);
                }

                if ($field === 'script-src' && preg_match('~\Asha256-([a-zA-Z0-9+/]{43}=)\z~', $entry, $matches)
                    && base64_encode(base64_decode($matches[1], true)) === $matches[1]) {
                    $sources[$field][] = $entry;
                    continue;
                }

                if (!preg_match('~\Ahttps://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?/?\z~i', $entry, $matches)
                    || !filter_var($matches[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                    || str_ends_with($matches[1], '.') || (int) ($matches[2] ?? 443) > 65535) {
                    self::invalid('Укажите точный адрес вида https://cdn.example.com без пути или параметров.', '.sources.'.$field);
                }
                $sources[$field][] = strtolower(rtrim($entry, '/'));
            }
            if (count($entries) > 50 && count(array_diff($entries, $defaults)) > 50) {
                self::invalid('Укажите до 50 своих источников для каждого типа.', '.sources.'.$field);
            }
        }
        foreach ($sources as $field => $entries) {
            $sources[$field] = array_values(array_unique($entries));
        }

        $selection = ['services' => [], 'sources' => $sources];
        $header = self::build($selection);
        if (strlen($header) > 4096) {
            self::invalid('Заголовок CSP превышает 4096 байт. Удалите лишние источники.');
        }

        return [$selection, $header];
    }

    private static function build(array $selection): string
    {
        $rules = array_filter(config('cms.security_headers.csp', []), fn ($rule) => $rule !== null && $rule !== '');
        $original = $rules;
        foreach ($selection['sources'] as $field => $sources) {
            // frame-ancestors never inherits default-src. Only named parents may embed the site.
            $fallback = match ($field) {
                'frame-ancestors' => '',
                'frame-src' => $original['child-src'] ?? $original['default-src'] ?? '',
                default => $original['default-src'] ?? '',
            };
            $base = $original[$field] ?? $fallback;
            $tokens = preg_split('/\s+/', $base, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($sources as $source) {
                $tokens[] = str_starts_with($source, 'sha256-') ? "'".$source."'" : $source;
            }
            $rules[$field] = implode(' ', array_diff(array_unique($tokens), ["'none'"]));
        }

        $parts = [];
        foreach ($rules as $field => $values) {
            $parts[] = $field.' '.$values;
        }

        return implode('; ', $parts);
    }
}
