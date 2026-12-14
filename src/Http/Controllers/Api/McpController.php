<?php

namespace Templite\Cms\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Templite\Cms\Services\Ai\Tools\ToolCatalog;
use Templite\Cms\Services\Ai\Tools\ToolRegistry;
use Templite\Cms\Services\Mcp\McpCodeFiles;
use Templite\Cms\Services\Mcp\McpGateway;
use Templite\Cms\Services\Mcp\McpPrompts;
use Templite\Cms\Services\Mcp\McpScope;

/** MCP-шлюз для Node-прокси @templite/mcp-server. */
class McpController extends Controller
{
    public function __construct(
        private readonly McpGateway $gateway,
        private readonly McpPrompts $prompts,
    ) {
    }

    public function manifest(Request $request): JsonResponse
    {
        $manifest = $this->gateway->manifest($this->scope($request));

        return $this->success($manifest)->header('X-Mcp-Manifest-Hash', $manifest['hash']);
    }

    public function call(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'arguments' => 'nullable|array',
        ]);

        $scope = $this->scope($request);
        $result = $this->gateway->call($scope, $data['name'], $data['arguments'] ?? []);

        // Хэш после вызова: прокси перечитает манифест, если набор изменился.
        return $this->success($result)->header('X-Mcp-Manifest-Hash', $this->gateway->manifest($scope)['hash']);
    }

    public function download(Request $request, string $id, McpCodeFiles $files, ToolRegistry $tools): Response
    {
        if (!$tools->allows('get_code_files', ToolCatalog::CHANNEL_MCP, $this->scope($request))) {
            return $this->error('Недостаточно прав для скачивания.', 403);
        }
        $manager = $request->user();
        $record = $files->lookup($manager->currentAccessToken(), $id);
        if (!$record) {
            return $this->error('Ссылка недоступна или срок её действия истёк.', 404);
        }
        if (!$manager->hasPermission(McpCodeFiles::permission($record['selector']))) {
            return $this->error('Недостаточно прав для скачивания.', 403);
        }
        $stream = $files->open($record);
        if (!$stream) {
            return $this->error('Исходник изменился или удалён. Повтори get_code_files.', 409);
        }

        return response()->streamDownload(static function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $record['name'], [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function prompt(Request $request, string $name): JsonResponse
    {
        $args = $request->validate([
            'args' => 'nullable|array',
            'args.*' => 'nullable|string|max:5000',
        ])['args'] ?? [];

        $text = $this->prompts->render($name, $args, $this->scope($request)->profile);

        if ($text === null) {
            return $this->error("Сценария {$name} нет.", 404);
        }

        return $this->success(['text' => $text]);
    }

    private function scope(Request $request): McpScope
    {
        return $request->attributes->get('mcp.scope');
    }
}
