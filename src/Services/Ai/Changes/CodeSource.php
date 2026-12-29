<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\BlockCodeController;
use Templite\Cms\Http\Controllers\Api\ComponentCodeController;
use Templite\Cms\Http\Controllers\Api\TemplateCodeController;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\BlockPreset;
use Templite\Cms\Models\BlockType;
use Templite\Cms\Models\Component;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\TemplatePage;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\BladeSecurityValidator;
use Templite\Cms\Services\BlockRenderer;
use Templite\Cms\Services\ScssTokenFallback;

/** The model never chooses a file path. Only CMS-managed sources are writable. */
final readonly class CodeSource
{
    private const MODELS = [
        'block' => Block::class, 'component' => Component::class, 'template' => TemplatePage::class,
    ];

    private const CONTROLLERS = [
        'block' => BlockCodeController::class, 'component' => ComponentCodeController::class,
        'template' => TemplateCodeController::class,
    ];

    public function __construct(private BlockRenderer $renderer, private BladeSecurityValidator $blade) {}

    public function target(string $kind, array $args): array
    {
        $id = $args['target_id'] ?? null;
        $model = self::MODELS[$kind];
        $row = $id ? $model::find($id) : null;
        if ($id && ! $row) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        $target = [
            'kind' => $kind, 'id' => $id, 'slug' => $row?->slug ?? $args['slug'],
            'name' => $row?->name ?? $args['name'],
        ];
        if ($kind === 'block' && ! $id) {
            $target += array_intersect_key($args, array_flip(['description', 'tags']));
            $target['category_id'] = $args['block_type_id'] ?? BlockType::orderBy('order')->orderBy('id')->value('id')
                ?? throw new ConnectionError('NO_BLOCK_CATEGORY');
        }
        if ($kind === 'component' && ! $id) {
            $target += array_intersect_key($args, array_flip(['description', 'params']));
        }
        if (isset($args['page_id'])) {
            $target['page_id'] = $args['page_id'];
        }

        return $target;
    }

    private function directory(array $target): string
    {
        $slug = $target['slug'];
        $kind = $target['kind'];
        if (! isset(self::MODELS[$kind]) || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,119}\z/', $slug)) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        $directory = storage_path('cms/'.$kind.'s/'.$slug);
        foreach ([$directory, dirname($directory), dirname($directory, 2)] as $path) {
            if (is_link($path)) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
        }

        return $directory;
    }

    private function files(array $target): array
    {
        return [$target['kind'] === 'component' ? 'index.blade.php' : 'template.blade.php', 'style.scss', 'style.css', 'script.js'];
    }

    /** Snapshot of the four physical files, including absence and the CSS fallback. */
    public function filesOnDisk(array $target): array
    {
        $directory = $this->directory($target);
        $files = [];
        foreach ($this->files($target) as $name) {
            $path = $directory.'/'.$name;
            if (is_link($path) || (file_exists($path) && (! is_file($path) || filesize($path) > 262144))) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            $files[$name] = is_file($path) ? file_get_contents($path) : null;
        }

        return $files;
    }

    /** Restore touched files on a failed write or database rollback. */
    public function undoWrite(array $target, array $files, bool $existed): void
    {
        $directory = $this->directory($target);
        foreach ($this->files($target) as $name) {
            $path = $directory.'/'.$name;
            if ($files[$name] !== null) {
                file_put_contents($path, $files[$name], LOCK_EX);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }
        if (! $existed && is_dir($directory) && count(scandir($directory)) === 2) {
            rmdir($directory);
        }
    }

    public function snapshot(array $target): ?array
    {
        $kind = $target['kind'];
        $slug = $target['slug'];
        $directory = $this->directory($target);
        $row = self::MODELS[$kind]::where('slug', $slug)->lockForUpdate()->first();
        if ($row?->id !== $target['id'] || ($row && ($row->slug !== $slug || $row->name !== $target['name'] || ($row->source ?? 'database') !== 'database'))) {
            return null;
        }
        $path = match ($kind) {
            'block' => $this->renderer->resolveBlockPath($row ?? new Block(['slug' => $slug])),
            'component' => $this->renderer->resolveComponentPath($slug),
            'template' => null,
        };
        if (($path && $path !== $directory) || (! $row && file_exists($directory))) {
            return null;
        }
        if (isset($target['category_id']) && ! BlockType::whereKey($target['category_id'])->exists()) {
            return null;
        }
        $page = null;
        if (isset($target['page_id'])) {
            $page = Page::lockForUpdate()->find($target['page_id']);
            if (! $page) {
                return null;
            }
        }
        $files = $this->filesOnDisk($target);
        $code = [
            'template' => $files[$this->files($target)[0]] ?? '',
            'style' => $files['style.scss'] ?? $files['style.css'] ?? '',
            'script' => $files['script.js'] ?? '',
        ];
        $fingerprint = [$files, $row?->getRawOriginal(), $page?->getRawOriginal()];
        if ($row && $kind !== 'component') {
            $fingerprint[] = $row->fields()->orderBy('id')->get()->toArray();
        }
        if ($page) {
            $fingerprint[] = $page->pageBlocks()->orderBy('id')->get()->map->getRawOriginal()->all();
        }

        return [
            'revision' => hash('sha256', serialize($fingerprint)), 'code' => $code,
            'page_title' => $page?->title, 'exists' => is_dir($directory),
        ];
    }

    /** Page bundles, metadata and library tags come from the CMS, never from the model. */
    public static function templateBody(string $document): string
    {
        [$head, $tail] = explode("@yield('blocks')", self::templateStub(), 2);
        if (str_starts_with($document, $head) && str_ends_with($document, $tail)) {
            return substr($document, strlen($head), -strlen($tail));
        }

        return $document;
    }

    private static function templateStub(): string
    {
        return file_get_contents(dirname(__DIR__, 4).'/stubs/template.blade.php');
    }

    private function templateDocument(string $html): string
    {
        if (preg_match('~<(?:!doctype|html|head|body)\b~i', $html)) {
            return $html;
        }

        return str_replace("@yield('blocks')", $html, self::templateStub());
    }

    public function changes(array $target, array $args, array $current): array
    {
        $code = array_intersect_key($args, $current);
        if (! $target['id'] && ! $code) {
            return $target['kind'] === 'template' ? ['template' => self::templateStub()] : [];
        }
        if (isset($code['template'])) {
            $html = $code['template'];
            if ($target['kind'] === 'template' && (! $target['id'] || self::templateBody($current['template']) !== $current['template'])) {
                $code['template'] = $html = $this->templateDocument($html);
            }
            if ($target['kind'] === 'template') {
                $html = str_replace('<script src="{{ $assets[\'js\'] }}"></script>', '', $html);
            }
            if (preg_match('~<\?|@php\b|<\s*(script|iframe|object|embed)\b|\son[a-z]+\s*=|javascript\s*:~iu', $html)
                || ($target['kind'] === 'template' && ! preg_match('~@yield\(\s*[\'"]blocks[\'"]\s*\)~', $html))
                || ! $this->blade->isValid($html)) {
                throw new ConnectionError('CODE_INVALID');
            }
        }
        if (isset($code['style'])) {
            if (preg_match('/@(?:import|use|forward)\b|<\s*\/?style\b/iu', $code['style'])) {
                throw new ConnectionError('CODE_INVALID');
            }
            if ($target['kind'] === 'block') {
                $code['style'] = app(ScssTokenFallback::class)->apply($code['style']);
            }
        }
        $changed = array_diff_assoc($code, $current);
        if (! $changed) {
            throw new ConnectionError('CODE_UNCHANGED');
        }

        return $changed;
    }

    public function create(array $target, array $fields): Model
    {
        $attrs = ['name' => $target['name'], 'slug' => $target['slug']];
        $attrs += array_intersect_key($target, array_flip(['description', 'params', 'tags']));
        $row = match ($target['kind']) {
            'template' => TemplatePage::create($attrs),
            'component' => Component::create($attrs + ['source' => 'database', 'params' => []]),
            'block' => Block::create($attrs + ['source' => 'database', 'block_type_id' => $target['category_id']]),
        };
        if ($fields) {
            $order = 0;
            foreach ($fields as $key => $value) {
                $row->fields()->create([
                    'key' => $key, 'name' => str_replace('_', ' ', ucfirst($key)),
                    'type' => mb_strlen($value) > 90 ? 'textfield' : 'text', 'order' => ++$order,
                ]);
            }
            BlockPreset::create([
                'block_id' => $row->id, 'name' => 'Начальное наполнение', 'slug' => 'ai-default-'.$row->id,
                'type' => 'local', 'is_default' => true, 'data' => $fields,
            ]);
        }

        return $row;
    }

    /** The caller already holds the editor's CodeWriteLock. No preview or test action. */
    public function write(Manager $author, array $target, int $id, array $code): void
    {
        if ($target['kind'] === 'block') {
            $code['version_source'] = 'ai';
        }
        $request = Request::create('/api/cms/'.$target['kind'].'s/'.$id.'/code', 'PUT', $code);
        $request->setUserResolver(fn () => $author);
        $response = app(self::CONTROLLERS[$target['kind']])->saveCode($request, $id);
        if (! $response->isSuccessful()) {
            throw new ConnectionError('CODE_INVALID');
        }
    }
}
