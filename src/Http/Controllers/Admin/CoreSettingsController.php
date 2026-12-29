<?php

namespace Templite\Cms\Http\Controllers\Admin;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Templite\Cms\Http\CmsResponse;
use Templite\Cms\Models\CmsConfig;
use Templite\Cms\Services\ContentSecurityPolicy;

class CoreSettingsController extends Controller
{
    /**
     * Страница настроек ядра CMS.
     */
    public function index(): Response
    {
        // Ensure default settings exist
        CmsConfig::firstOrCreate(
            ['key' => 'admin_url'],
            [
                'value' => null,
                'type' => 'string',
                'group' => 'system',
                'label' => 'URL админки',
                'description' => 'Префикс URL админки (например: cms, admin). Если пусто — используется значение из ENV.',
                'order' => 0,
            ]
        );

        CmsConfig::firstOrCreate(
            ['key' => 'two_factor_mode'],
            [
                'value' => 'off',
                'type' => 'select',
                'group' => 'auth',
                'label' => 'Двухфакторная аутентификация',
                'description' => 'Режим 2FA: выключена, по желанию менеджера или обязательная для всех.',
                'order' => 10,
            ]
        );

        CmsConfig::firstOrCreate(
            ['key' => 'two_factor_trust_days'],
            [
                'value' => '0',
                'type' => 'integer',
                'group' => 'auth',
                'label' => 'Доверие устройству (дней)',
                'description' => '0 — спрашивать код при каждом входе. Больше 0 — запоминать устройство на указанное количество дней.',
                'order' => 11,
            ]
        );

        // Медиа: допустимые расширения файлов
        $defaultExtensions = collect(config('cms.allowed_file_types', []))
            ->flatten()->unique()->sort()->values()->implode(', ');

        CmsConfig::firstOrCreate(
            ['key' => 'allowed_file_extensions'],
            [
                'value' => $defaultExtensions,
                'type' => 'string',
                'group' => 'media',
                'label' => 'Разрешённые расширения файлов',
                'description' => 'Расширения через запятую (например: jpg, png, pdf, doc). Загрузка файлов с расширениями не из этого списка будет отклонена.',
                'order' => 20,
            ]
        );

        // Страница получает настройки напрямую, без API: MCP-переключатель
        // должен появляться и на новой установке, и после обновления.
        CmsConfig::updateOrCreate(
            ['key' => 'mcp.enabled'],
            [
                'type' => 'boolean',
                'group' => 'system',
                'label' => 'MCP-доступ',
                'description' => 'Разрешить внешним AI-клиентам (Claude Code, Cursor и др.) работать с сайтом через @templite/mcp-server. Токены менеджеры выпускают в своём профиле.',
                'order' => 50,
            ]
        );

        $settings = CmsConfig::whereNotIn('key', [ContentSecurityPolicy::KEY, 'ai.enabled'])->orderBy('order')->get();

        $grouped = $settings->groupBy('group')->map(function ($items) {
            return $items->values();
        });

        return CmsResponse::page('packages/templite/cms/resources/js/entries/core-settings.js', [
            'settings' => $settings,
            'grouped' => $grouped,
            'csp' => ContentSecurityPolicy::settings(),
            'canEditCsp' => auth('manager')->user()?->hasPermission('settings.edit') ?? false,
        ], ['title' => 'Настройки ядра']);
    }
}
