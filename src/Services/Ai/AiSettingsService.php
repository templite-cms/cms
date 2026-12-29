<?php

namespace Templite\Cms\Services\Ai;

use Templite\Cms\Models\CmsConfig;

class AiSettingsService
{
    public function isEnabled(): bool
    {
        return (bool) CmsConfig::getValue('ai.enabled', false);
    }

    public function save(bool $enabled): void
    {
        CmsConfig::updateOrCreate(['key' => 'ai.enabled'], [
            'value' => $enabled ? '1' : '0',
            'type' => 'boolean',
            'group' => 'ai',
            'label' => 'Templite AI',
        ]);
        CmsConfig::clearCache();
    }
}
