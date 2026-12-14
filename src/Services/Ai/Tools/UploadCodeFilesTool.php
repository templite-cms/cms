<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\PersonalAccessToken;
use Templite\Cms\Http\Controllers\Api\BlockCodeController;
use Templite\Cms\Http\Controllers\Api\ComponentCodeController;
use Templite\Cms\Http\Controllers\Api\TemplateCodeController;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\BladeSecurityValidator;
use Templite\Cms\Services\BlockRenderer;
use Templite\Cms\Services\CodeWriteLock;
use Templite\Cms\Services\Mcp\McpCodeFiles;
use Templite\Cms\Services\ScssTokenFallback;

final class UploadCodeFilesTool implements Tool
{
    private const MAX_BYTES = 32 * 1024 * 1024;

    public function __construct(private readonly McpCodeFiles $files) {}

    public function name(): string
    {
        return 'upload_code_files';
    }

    /** Клиент передаёт только идентификатор копии. Multipart собирает локальный прокси. */
    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'checkout_id' => ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$', 'description' => 'Из ответа get_code_files с delivery=local'],
                'parts' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'uniqueItems' => true,
                    'items' => ['type' => 'string', 'enum' => McpCodeFiles::PARTS],
                    'description' => 'По умолчанию все изменённые части скачанного набора',
                ],
                'dry_run' => ['type' => 'boolean', 'default' => false, 'description' => 'Проверить версии, Blade и SCSS без записи и рендера'],
            ],
            'required' => ['checkout_id'], 'additionalProperties' => false,
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if (isset($args['checkout_id'])) {
            return ['error' => 'proxy_update_required', 'hint' => 'Для отправки локальных файлов обнови прокси @templite/mcp-server.'];
        }
        $parts = implode(',', McpCodeFiles::PARTS);
        $input = validator($args, [
            'target' => 'required|array:type,id,slug',
            'target.type' => 'required|string|in:block,component,template',
            'target.id' => 'required|integer|min:1',
            'target.slug' => 'required|string|max:255|regex:/^[a-zA-Z0-9_-]+$/D',
            'dry_run' => 'required|boolean',
            'files' => 'required|array:'.$parts,
            'files.*' => 'required|file|max:32768',
            'base' => 'required|array:'.$parts,
            'base.*' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'sha256' => 'required|array:'.$parts,
            'sha256.*' => 'required|string|regex:/^[a-f0-9]{64}$/D',
        ])->validate();

        ['type' => $type, 'id' => $id, 'slug' => $slug] = $input['target'];
        $id = (int) $id;
        $selector = $type === 'component' ? 'component_slug' : $type.'_id';
        $manager = auth()->user();
        $token = $manager?->currentAccessToken();
        if (!$token instanceof PersonalAccessToken || !$token->can('mcp:code') || !$token->can('mcp:read')
            || !$manager->hasPermission(McpCodeFiles::permission($selector))
            || !$manager->hasPermission(McpCodeFiles::permission($selector, 'code'))) {
            return ['error' => 'forbidden'];
        }

        $files = $input['files'];
        if (count($files) !== count($input['base']) || count($files) !== count($input['sha256'])) {
            return ['error' => 'validation_failed', 'hint' => 'Получен неполный набор файлов.'];
        }

        $total = 0;
        $code = [];
        foreach ($files as $part => $file) {
            if (!$file instanceof UploadedFile || !isset($input['base'][$part], $input['sha256'][$part])) {
                return ['error' => 'validation_failed', 'part' => $part];
            }
            $total += $file->getSize();
            if ($total > self::MAX_BYTES) {
                return ['error' => 'upload_too_large', 'hint' => 'Отправляй до 32 МиБ за один вызов, выбери parts.'];
            }
            $text = $file->get();
            if (!is_string($text) || !hash_equals($input['sha256'][$part], hash('sha256', $text))
                || !mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0") || trim($text) === '') {
                return ['error' => 'validation_failed', 'part' => $part, 'hint' => 'Нужен непустой текст UTF-8 с верной SHA-256. Удаление файла через загрузку запрещено.'];
            }
            $code[$part] = $text;
        }

        return CodeWriteLock::for($type, $id)->get(function () use ($selector, $type, $id, $slug, $input, $code) {
            $source = $this->files->editable($selector, $type === 'component' ? $slug : $id);
            if (!$source) {
                return ['error' => 'read_only', 'hint' => 'Редактировать можно только исходники CMS в storage.'];
            }
            $conflicts = [];
            foreach ($input['base'] as $part => $sha) {
                $path = $source['paths'][$part] ?? null;
                if ($source['target']['id'] !== $id || $source['target']['slug'] !== $slug
                    || !$path || @hash_file('sha256', $path) !== $sha) {
                    $conflicts[] = $part;
                }
            }
            if ($conflicts) {
                return ['error' => 'version_conflict', 'parts' => $conflicts, 'hint' => 'В CMS уже другая версия. Скачай новую копию и перенеси правки.'];
            }

            $destinations = array_intersect_key($source['paths'], $code);
            foreach ($destinations as $part => $path) {
                if ($part === 'style') {
                    $path = $destinations[$part] = dirname($path).'/style.scss';
                }
                if (!is_writable(file_exists($path) ? $path : dirname($path))) {
                    return ['error' => 'read_only', 'part' => $part];
                }
            }

            return $this->apply($type, $id, $slug, $code, $destinations, (bool) $input['dry_run']);
        }) ?: ['error' => 'code_busy', 'hint' => 'Код уже сохраняется. Повтори проверку позже.'];
    }

    private function apply(string $type, int $id, string $slug, array $code, array $destinations, bool $dryRun): array
    {
        if (isset($code['template'])) {
            $errors = app(BladeSecurityValidator::class)->validate($code['template']);
            if ($errors) {
                return ['error' => 'validation_failed', 'part' => 'template', 'details' => $errors];
            }
        }
        if (isset($code['style'])) {
            if ($type === 'block') {
                $code['style'] = app(ScssTokenFallback::class)->apply($code['style']);
            }
            $styles = app(BlockRenderer::class)->previewStyles($code['style'], null, $type === 'block' ? $slug : null);
            if (isset($styles['error'])) {
                return ['error' => 'validation_failed', 'part' => 'style', 'message' => mb_substr($styles['error'], 0, 1000)];
            }
        }
        if ($dryRun) {
            return ['status' => 'validated', 'checked_parts' => array_keys($code)];
        }

        $controller = match ($type) {
            'block' => BlockCodeController::class,
            'template' => TemplateCodeController::class,
            'component' => ComponentCodeController::class,
        };
        $request = Request::create("/api/cms/{$type}s/{$id}/code", 'PUT', $code + ['version_source' => 'ai']);
        $request->setUserResolver(fn () => auth()->user());
        try {
            $result = app($controller)->saveCode($request, $id)->getData(true);
        } catch (\Throwable $e) {
            report($e);

            return ['error' => 'save_failed', 'hint' => 'Проверь файлы в CMS перед повтором. Часть изменений могла сохраниться.'];
        }
        if (!($result['success'] ?? false)) {
            return ['error' => 'save_failed', 'message' => $result['message'] ?? null];
        }

        $sha256 = [];
        foreach ($destinations as $part => $path) {
            $sha256[$part] = @hash_file('sha256', $path);
            if ($sha256[$part] !== hash('sha256', $code[$part])) {
                return ['error' => 'save_failed', 'part' => $part, 'hint' => 'Содержимое после записи не совпало. Проверь файлы в CMS перед повтором.'];
            }
        }

        return [
            'status' => 'saved', 'saved_parts' => array_keys($code), 'sha256' => $sha256,
            'warnings' => $result['data']['warnings'] ?? [],
        ];
    }
}
