<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\ActionController;
use Templite\Cms\Models\Action;
use Templite\Cms\Services\Ai\EditorContext;

/** Управление HTTP-доступом через MCP с валидацией и аудитом штатного API. */
class UpdateActionTool implements Tool
{
    use ChecksCodePermission;

    public function name(): string
    {
        return 'update_action';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action_id' => ['type' => 'integer', 'description' => 'ID action из list_actions или create_action'],
                'allow_http' => ['type' => 'boolean', 'description' => 'true — разрешить /action/{slug}, false — закрыть HTTP-доступ'],
            ],
            'required' => ['action_id', 'allow_http'],
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyIfNoCodePermission('actions.code')) {
            return $denied;
        }

        $actionId = (int) ($args['action_id'] ?? 0);
        if (! Action::find($actionId)) {
            return ['error' => 'action_not_found', 'action_id' => $actionId];
        }

        $request = Request::create("/api/cms/actions/{$actionId}", 'PUT', [
            'allow_http' => $args['allow_http'] ?? null,
        ]);
        $request->setUserResolver(fn () => $this->currentManager());
        $response = app(ActionController::class)->update($request, $actionId);
        $payload = $response->getData(true);

        if (($payload['success'] ?? false) !== true) {
            return ['error' => 'update_failed', 'message' => $payload['message'] ?? null];
        }

        return [
            'status' => 'saved',
            'action_id' => $actionId,
            'allow_http' => (bool) $payload['data']['allow_http'],
        ];
    }
}
