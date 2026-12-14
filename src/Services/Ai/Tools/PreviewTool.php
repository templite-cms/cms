<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Templite\Cms\Http\Middleware\GlobalFieldsMiddleware;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Runs\RunSettings;

abstract class PreviewTool implements Tool
{
    use ChecksCodePermission;

    private const HTML_LIMIT = 4000;

    public function name(): string
    {
        return 'preview_'.static::KIND;
    }

    public function definition(): array
    {
        $key = static::KIND.'_id';

        return [
            'type' => 'object',
            'properties' => [
                $key => ['type' => 'integer', 'minimum' => 1],
                'template' => ['type' => 'string', 'description' => 'Blade-черновик. Без него берётся сохранённая разметка'],
                'style' => ['type' => 'string', 'description' => 'SCSS-черновик'],
                'script' => ['type' => 'string', 'description' => 'JS-черновик'],
                'preview_id' => ['type' => 'string', 'description' => 'Для продолжения того же рендера в течение 5 минут. Передай ID объекта и offset без черновиков'],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Смещение в символах из next_offset'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::HTML_LIMIT, 'default' => self::HTML_LIMIT],
            ],
            'required' => [$key],
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        $kind = static::KIND;
        $key = $kind.'_id';
        $permission = $kind.'s.code';
        if ($denied = $this->denyDraftWithoutCodePermission($args, $permission)) {
            return $denied;
        }

        $input = validator($args, [
            $key => 'required|integer|min:1',
            'preview_id' => 'sometimes|string|size:32|regex:/^[a-f0-9]+$/',
            'offset' => 'sometimes|integer|min:0',
            'limit' => 'sometimes|integer|min:1|max:'.self::HTML_LIMIT,
            'template' => 'sometimes|string|missing_with:preview_id',
            'style' => 'sometimes|string|missing_with:preview_id',
            'script' => 'sometimes|string|missing_with:preview_id',
        ])->validate();
        $id = (int) $input[$key];
        if (!static::MODEL::whereKey($id)->exists()) {
            return ['error' => $kind.'_not_found', $key => $id];
        }

        $offset = (int) ($input['offset'] ?? 0);
        $limit = (int) ($input['limit'] ?? self::HTML_LIMIT);
        $token = $input['preview_id'] ?? bin2hex(random_bytes(16));
        $managerId = $this->currentManager()?->getAuthIdentifier();
        $cacheKey = "cms:preview:{$managerId}:{$kind}:{$id}:{$token}";

        // Повтор рендера блока мог бы заново выполнить привязанные actions.
        if (isset($input['preview_id'])) {
            $snapshot = Cache::get($cacheKey);
            if (!$snapshot) {
                return ['ok' => false, 'error' => 'preview_expired', 'message' => 'Снимок недоступен. Создай новое превью.'];
            }
            if ($snapshot['draft'] && ($denied = $this->denyIfNoCodePermission($permission))) {
                return $denied;
            }

            return $this->chunk($snapshot['html'], $token, $offset, $limit);
        }

        $payload = [];
        foreach (['template', 'style', 'script'] as $part) {
            if (isset($input[$part])) {
                $payload[$kind === 'block' ? $part : $part.'_code'] = $input[$part];
            }
        }
        $request = Request::create("/api/cms/{$kind}s/{$id}/preview", 'POST', $payload);
        $request->setUserResolver(fn () => $this->currentManager());

        try {
            $response = app(GlobalFieldsMiddleware::class)->handle(
                $request, fn (Request $request) => app(static::CONTROLLER)->preview($request, $id)
            );
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $kind === 'block' ? 'unsafe_or_failed' : 'render_failed', 'message' => $e->getMessage()];
        }

        $data = $response->getData(true)['data'] ?? [];
        $html = (string) ($data['html'] ?? '');
        if (preg_match('/<strong>(?:Template|Component) Error:<\/strong><br>(.*?)<\/div>/s', $html, $match)) {
            return ['ok' => false, 'error' => 'template_error', 'message' => trim(html_entity_decode(strip_tags($match[1])))];
        }
        if (isset($data['scss_error'])) {
            return ['ok' => false, 'error' => 'scss_error', 'message' => $data['scss_error']];
        }

        $result = $this->chunk($html, $token, $offset, $limit);
        if ($result['truncated']) {
            Cache::put($cacheKey, ['html' => $html, 'draft' => $payload !== []], now()->addMinutes(5));
        }

        return $result;
    }

    private function chunk(string $html, string $token, int $offset, int $limit): array
    {
        $total = mb_strlen($html);
        // Кавычки, переводы строк и слеши после JSON-кодирования занимают больше одного символа.
        do {
            $part = mb_substr($html, $offset, $limit);
            $end = $offset + mb_strlen($part);
            $result = [
                'ok' => true, 'html' => $part, 'truncated' => $end < $total,
                'total' => $total, 'offset' => $offset, 'next_offset' => $end < $total ? $end : null,
            ];
            if ($end < $total) {
                $result['preview_id'] = $token;
            }
            $limit = intdiv($limit, 2);
        } while ($limit > 0 && mb_strlen(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) > RunSettings::toolResultLimit());

        return $result;
    }
}
