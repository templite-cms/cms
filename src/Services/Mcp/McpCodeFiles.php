<?php

namespace Templite\Cms\Services\Mcp;

use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\Component;
use Templite\Cms\Models\TemplatePage;
use Templite\Cms\Services\BlockRegistry;
use Templite\Cms\Services\ComponentRegistry;

/** В кэше храним ссылку на сущность и версию файла, без пути, кода и секрета токена. */
final class McpCodeFiles
{
    public const PARTS = ['template', 'style', 'script'];

    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly ComponentRegistry $components,
    ) {}

    public static function permission(string $selector, string $action = 'view'): string
    {
        return match ($selector) {
            'block_id' => 'blocks.'.$action,
            'template_id' => 'templates.'.$action,
            'component_slug' => 'components.'.$action,
        };
    }

    /** Записывать можно только в тот же storage-каталог, из которого читали. */
    public function editable(string $selector, int|string $ref): ?array
    {
        [$type, $row] = match ($selector) {
            'block_id' => ['block', Block::find($ref)],
            'template_id' => ['template', TemplatePage::find($ref)],
            'component_slug' => ['component', Component::where('slug', $ref)->first()],
        };
        if (!$row || !preg_match('/^[a-zA-Z0-9_-]+$/D', $row->slug)) {
            return null;
        }

        $paths = $this->paths($selector, $ref);
        $dir = storage_path('cms/'.$type.'s/'.$row->slug);
        if (!$paths || dirname(reset($paths)) !== $dir || is_link(dirname($dir)) || is_link($dir)) {
            return null;
        }
        // Контроллеры записывают SCSS даже для старых style.css. У блоков
        // версия также включает части, которые клиент не редактировал.
        foreach (['template.blade.php', 'index.blade.php', 'style.scss', 'style.css', 'script.js'] as $name) {
            $path = $dir.'/'.$name;
            if (is_link($path) || (file_exists($path) && (!is_file($path) || stat($path)['nlink'] > 1))) {
                return null;
            }
        }

        return [
            'target' => ['type' => $type, 'id' => $row->id, 'slug' => $row->slug],
            'paths' => $paths,
        ];
    }

    public function links(PersonalAccessToken $token, string $selector, int|string $ref, array $parts): array
    {
        $paths = $this->paths($selector, $ref);
        $expires = now()->addMinutes(5);
        $files = [];
        foreach ($parts as $part) {
            $path = $paths[$part] ?? null;
            if (!$path) {
                continue;
            }

            $sha256 = @hash_file('sha256', $path);
            $bytes = @filesize($path);
            if ($sha256 === false || $bytes === false) {
                return ['error' => 'download_unavailable'];
            }
            $id = bin2hex(random_bytes(16));
            $name = $selector === 'component_slug' && $part === 'template' ? 'index.blade.php' : basename($path);
            $record = compact('selector', 'ref', 'part', 'sha256', 'name');
            if (!Cache::put($this->key($token, $id), $record, $expires)) {
                return ['error' => 'download_unavailable'];
            }

            $files[] = [
                'part' => $part, 'name' => $name, 'bytes' => $bytes, 'sha256' => $sha256,
                'id' => $id, 'url' => route('cms.api.mcp.files.show', ['id' => $id]),
            ];
        }

        if (!$files) {
            return ['error' => 'files_not_found'];
        }

        return [
            $selector => $ref, 'delivery' => 'links', 'expires_at' => $expires->toIso8601String(),
            'files' => $files, 'missing' => array_values(array_diff($parts, array_column($files, 'part'))),
        ];
    }

    public function lookup(PersonalAccessToken $token, string $id): ?array
    {
        return Cache::get($this->key($token, $id));
    }

    private function key(PersonalAccessToken $token, string $id): string
    {
        return "cms:mcp:file:{$token->tokenable_id}:{$token->getKey()}:{$id}";
    }

    /** @return resource|null Дескриптор той версии, на которую выпущена ссылка. */
    public function open(array $record)
    {
        $path = $this->paths($record['selector'], $record['ref'])[$record['part']] ?? null;
        if (!$path || ($record['part'] === 'style' && basename($path) !== $record['name'])) {
            return null;
        }

        $stream = @fopen($path, 'rb');
        if (!$stream) {
            return null;
        }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        if (!hash_equals($record['sha256'], hash_final($hash)) || !rewind($stream)) {
            fclose($stream);

            return null;
        }

        return $stream;
    }

    /** Все имена фиксированы. Каталог определяется на сервере заново при каждом чтении. */
    private function paths(string $selector, int|string $ref): array
    {
        if ($selector === 'component_slug') {
            $entry = $this->components->find($ref);
            $dir = $entry['path'] ?? null;
            if ($dir && is_file($dir) && str_ends_with($dir, '.blade.php') && !is_link($dir)) {
                return ['template' => $dir];
            }
        } else {
            $model = $selector === 'block_id' ? Block::class : TemplatePage::class;
            $slug = $model::whereKey($ref)->value('slug');
            if (!$slug || !preg_match('/^[a-zA-Z0-9_-]+$/D', $slug)) {
                return [];
            }
            if ($selector === 'block_id') {
                // Произвольный path из БД не является разрешением на выгрузку каталога.
                $dir = $this->blocks->find($slug)['path'] ?? null;
                if (!$dir) {
                    $app = app_path('Blocks/'.$slug);
                    $dir = is_dir($app) ? $app : storage_path('cms/blocks/'.$slug);
                }
            } else {
                $dir = storage_path('cms/templates/'.$slug);
            }
        }
        if (!$dir || !is_dir($dir) || is_link($dir)) {
            return [];
        }

        $paths = [
            'template' => $dir.($selector === 'component_slug' ? '/index.blade.php' : '/template.blade.php'),
            'style' => $dir.(is_file($dir.'/style.scss') ? '/style.scss' : '/style.css'),
            'script' => $dir.'/script.js',
        ];

        return array_filter($paths, fn (string $path) => !is_link($path) && is_file($path) && is_readable($path));
    }
}
