<?php

namespace Templite\Cms\Http\Controllers\Api\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\Controller;
use Templite\Cms\Services\Ai\AiSettingsService;

class AiSettingsController extends Controller
{
    public function __construct(private readonly AiSettingsService $settings) {}

    public function show(): JsonResponse
    {
        return $this->success(['enabled' => $this->settings->isEnabled()]);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($request->isJson() && ! $request->query->count(), 400);
        abort_if(array_diff(array_keys($request->json()->all()), ['enabled']), 422);
        $data = $request->validate(['enabled' => ['required', 'boolean:strict']]);
        $this->settings->save($data['enabled']);
        $this->logAction('update', 'ai_settings', null, $data);

        return $this->success(['saved' => true], 'Настройки сохранены.');
    }
}
