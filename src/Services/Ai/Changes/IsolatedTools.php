<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\Cache;
use Templite\Cms\Models\Action;
use Templite\Cms\Models\Component;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\ActionCodeValidator;
use Templite\Cms\Services\ActionRegistry;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Gateway\GatewayContext;
use Templite\Cms\Services\Ai\Tools\GetBlockCodeTool;
use Templite\Cms\Services\Ai\Tools\GetComponentCodeTool;
use Templite\Cms\Services\Ai\Tools\GetTemplateCodeTool;
use Templite\Cms\Services\BladeSecurityValidator;

/** File transport is local to this installation. No Docker socket or fallback to the web process. */
final class IsolatedTools
{
    private function directory(string $worker): string
    {
        return base_path('storage/app/ai-tools/'.$worker);
    }

    public function available(string $worker): bool
    {
        $path = $this->directory($worker).'/ready';
        clearstatcache(true, $path);

        return is_file($path) && ! is_link($path) && filemtime($path) >= time() - 30;
    }

    public function request(string $worker, array $job): array
    {
        $input = json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($input) > 524288) {
            throw new ConnectionError('PAYLOAD_TOO_LARGE');
        }
        if (! in_array($worker, ['php', 'js', 'fetch'], true) || ! $this->available($worker)) {
            throw new ConnectionError('ISOLATION_UNAVAILABLE');
        }
        $file = $this->directory($worker).'/'.bin2hex(random_bytes(16)).'.json';
        $out = $file.'.out';
        try {
            if (@file_put_contents($file.'.part', $input) !== strlen($input) || ! @rename($file.'.part', $file)) {
                throw new ConnectionError('ISOLATION_UNAVAILABLE');
            }
            $until = microtime(true) + ($worker === 'fetch' ? 13 : 9);
            do {
                usleep(50000);
                clearstatcache(true, $out);
                if (is_file($out) && ! is_link($out) && filesize($out) <= ($worker === 'fetch' ? 14000000 : 524288)) {
                    $result = json_decode(file_get_contents($out), true, 32);
                    if (is_array($result)) {
                        return $result;
                    }
                    break;
                }
            } while (microtime(true) < $until);
            throw new ConnectionError('ISOLATION_UNAVAILABLE');
        } finally {
            foreach ([$file.'.part', $file, $out] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    public function inspect(array $code, bool $syntaxOnly = false): array
    {
        if (trim($code['script'] ?? '') !== '') {
            $result = $this->request('js', ['script' => $code['script']]);
            if (empty($result['ok'])) {
                return ['error' => 'js_error'];
            }
        }
        $template = $code['template'] ?? '';
        if ($template !== '' && ! app(BladeSecurityValidator::class)->isValid($template)) {
            return ['error' => 'unsafe_template'];
        }

        return $this->request('php', [
            'kind' => 'blade', 'syntax_only' => $syntaxOnly, 'template' => $template,
            'style' => $code['style'] ?? '', 'fields' => $code['fields'] ?? [], 'params' => $code['params'] ?? [],
        ]);
    }

    private function component(Component $component): array
    {
        $source = app(GetComponentCodeTool::class)->execute(['slug' => $component->slug], null);
        if (($source['error'] ?? null) === 'component_not_found' && $component->source === 'database') {
            $source = ['code' => []];
        }
        $params = [];
        foreach ($component->params ?? [] as $param) {
            if (isset($param['key']) && is_string($param['key'])) {
                $params[$param['key']] = $param['default'] ?? '';
            }
        }

        return ['params' => $params] + $source;
    }

    public function preview(Manager $author, string $name, array $args, ?EditorContext $editor): array
    {
        $kind = substr($name, 8);
        $id = $args[$kind.'_id'];
        $token = $args['preview_id'] ?? bin2hex(random_bytes(16));
        $key = "ai:preview:{$author->id}:{$kind}:{$id}:".(int) config('templite-ai.send_code').":{$token}";
        if (isset($args['preview_id'])) {
            $html = Cache::get($key);
            if (! is_string($html)) {
                return ['error' => 'preview_expired'];
            }
        } else {
            $source = match ($kind) {
                'block' => app(GetBlockCodeTool::class)->execute(['block_id' => $id], $editor),
                'template' => app(GetTemplateCodeTool::class)->execute(['template_id' => $id], $editor),
                'component' => $this->component(Component::findOrFail($id)),
            };
            if (isset($source['error'])) {
                return ['error' => $source['error']];
            }
            $fields = [];
            foreach ($source['fields'] ?? [] as $field) {
                $fields[$field['key']] = match ($field['type']) {
                    'array', 'gallery' => [], 'number' => 1, 'boolean', 'checkbox' => false, default => 'Пример',
                };
            }
            $result = $this->inspect($args + ['fields' => $fields, 'params' => $source['params'] ?? []] + ($source['code'] ?? $source));
            if (empty($result['ok'])) {
                return ['error' => $result['error'] ?? 'render_failed'];
            }
            $html = $result['html'];
            if (strlen($html) > 160000) {
                return ['error' => 'render_too_large'];
            }
            // Never disclose a stored script or stylesheet when transfer of code is disabled.
            if (! config('templite-ai.send_code')) {
                $html = strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $html));
            }
            try {
                app(GatewayContext::class)->check(mb_str_split($html, 1500));
            } catch (ConnectionError) {
                return ['error' => 'private_context_unavailable'];
            }
        }
        $offset = $args['offset'] ?? 0;
        $total = mb_strlen($html);
        $part = mb_strcut(mb_substr($html, $offset, $args['limit'] ?? 4000), 0, 4800);
        $next = $offset + mb_strlen($part);
        $reply = ['ok' => true, 'html' => $part, 'offset' => $offset, 'total' => $total,
            'truncated' => $next < $total, 'next_offset' => $next < $total ? $next : null];
        if ($next < $total) {
            if (! isset($args['preview_id'])) {
                Cache::put($key, $html, now()->addMinutes(5));
            }
            $reply['preview_id'] = $token;
        }

        return $reply;
    }

    public function action(string $code, ?array $test = null): array
    {
        if (! app(ActionCodeValidator::class)->isValid($code) || ! ($class = ActionRegistry::declaredClass($code))) {
            return ['error' => 'validation_failed'];
        }
        $result = $this->request('php', [
            'kind' => 'action', 'class' => $class, 'code' => $code, 'execute' => $test !== null,
            'params' => $test['params'] ?? [], 'page_id' => $test['page_id'] ?? 1,
        ]);
        if (empty($result['ok']) || ! is_array($result['params'] ?? null) || ! is_array($result['returns'] ?? null)
            || ! is_bool($result['csrf'] ?? null) || ($test !== null && ! is_array($result['result'] ?? null))) {
            return ['error' => 'action_check_failed'];
        }

        return $result;
    }

    public function testAction(array $args, ?EditorContext $editor): array
    {
        $action = Action::find($args['action_id']);
        if (! $action) {
            return ['error' => 'action_not_found'];
        }
        $draft = $editor?->isActionEditorOpen($action->id) ? $editor->actionCode() : null;
        $code = $draft ?? app(ActionChanges::class)->read($action);
        if (! $code) {
            return ['error' => 'action_not_registered'];
        }
        $result = $this->action($code, $args);
        if (isset($result['error'])) {
            return $result;
        }
        $data = $result['result'];

        return ['status' => 'ok', 'fixture' => true, 'from_editor' => $draft !== null, 'keys' => array_keys($data), 'result' => $data];
    }
}
