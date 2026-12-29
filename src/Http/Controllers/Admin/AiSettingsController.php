<?php

namespace Templite\Cms\Http\Controllers\Admin;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Templite\Cms\Http\CmsResponse;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\AiSettingsService;
use Templite\Cms\Services\Ai\Connections\AiBrowser;

class AiSettingsController extends Controller
{
    public function index(AiSettingsService $settings): Response
    {
        /** @var Manager $manager */
        $manager = auth('manager')->user();
        abort_unless($manager->hasPermission('ai.use'), 403);

        return CmsResponse::page(
            'packages/templite/cms/resources/js/entries/ai-settings.js',
            [
                'connections_url' => AiBrowser::path(request()).'/connections',
                'settings' => ['enabled' => $settings->isEnabled()],
                'can' => [
                    'edit_settings' => $manager->hasPermission('settings.edit'),
                    'view_settings' => $manager->hasPermission('settings.view'),
                ],
            ],
            ['title' => 'AI-ассистент']
        );
    }
}
