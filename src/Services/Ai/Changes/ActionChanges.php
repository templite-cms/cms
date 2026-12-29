<?php

namespace Templite\Cms\Services\Ai\Changes;

use Composer\Autoload\ClassLoader;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Templite\Cms\Http\Controllers\Api\ActionController;
use Templite\Cms\Models\Action;
use Templite\Cms\Models\BlockAction;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\ActionCodeValidator;
use Templite\Cms\Services\Ai\Connections\ConnectionError;

final class ActionChanges
{
    public static function document(string $body): string
    {
        return str_starts_with(ltrim($body), '<?php') ? ltrim($body) : "<?php\n".$body;
    }

    private function path(string $slug): string
    {
        $path = storage_path('cms/actions/'.$slug.'.php');
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,254}\z/i', $slug)
            || is_link($path) || is_link(dirname($path)) || is_link(dirname($path, 2))) {
            throw new ConnectionError('SHARED_INVALID');
        }

        return $path;
    }

    public function read(Action $action): ?string
    {
        $path = $this->path($action->slug);
        if ($action->source !== 'storage') {
            $class = $action->class_name;
            if (! $class || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_\\\\]*\z/', $class)) {
                return null;
            }
            $path = null;
            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                if ($path = $loader->findFile($class)) {
                    break;
                }
            }
        }
        if (! $path || ! is_file($path) || filesize($path) > 160000) {
            return null;
        }

        return File::get($path);
    }

    public function snapshot(array $args): array
    {
        $action = isset($args['action_id']) ? Action::lockForUpdate()->findOrFail($args['action_id']) : null;
        $slug = $action?->slug ?? $args['slug'];
        $path = $this->path($slug);
        if ($action && $action->source !== 'storage') {
            throw new ConnectionError('ACCESS_DENIED');
        }
        if (! $action && (Action::whereSlug($slug)->lockForUpdate()->exists() || file_exists($path))) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        $code = $action ? $this->read($action) : null;
        if ($code === null && file_exists($path)) {
            throw new ConnectionError('SHARED_INVALID');
        }
        $blocks = $action ? BlockAction::where('action_id', $action->id)->orderBy('id')->lockForUpdate()->pluck('block_id')->all() : [];
        $pages = PageBlock::whereIn('block_id', $blocks)->orderBy('id')->lockForUpdate()->pluck('page_id', 'id')->all();
        $target = 'PHP · '.$slug;
        $before = ['code' => $code, 'blocks' => $blocks, 'allow_http' => $action?->allow_http ?? false];
        $revision = hash('sha256', serialize([$action?->getRawOriginal(), $before, $pages]));

        return compact('target', 'before', 'pages', 'revision');
    }

    public function inspect(array $args): array
    {
        if (! isset($args['code'])) {
            if ($args['allow_http'] ?? false) {
                throw new ConnectionError('CODE_INVALID');
            }

            return [];
        }
        $info = app(IsolatedTools::class)->action($args['code']);
        if (empty($info['ok']) || (isset($args['allow_http']) && $args['allow_http'] && ! $info['csrf'])) {
            throw new ConnectionError('CODE_INVALID');
        }
        if (isset($args['action_id']) && ! $info['csrf'] && Action::findOrFail($args['action_id'])->allow_http) {
            throw new ConnectionError('CODE_INVALID');
        }

        return ['params' => $info['params'], 'returns' => $info['returns'], 'csrf' => $info['csrf']];
    }

    public function apply(array $args, array $reviewed): array
    {
        $meta = $this->inspect($args);
        if (Arr::sortRecursive($meta) !== Arr::sortRecursive($reviewed)) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        $action = isset($args['action_id']) ? Action::lockForUpdate()->findOrFail($args['action_id']) : null;
        $old = $action ? ['code' => $this->read($action), 'attributes' => $action->only(['code_hash', 'params', 'returns'])] : null;
        $action ??= Action::create(['source' => 'storage', 'name' => $args['name'], 'slug' => $args['slug'],
            'description' => $args['description'] ?? null, 'allow_http' => $args['allow_http'] ?? false]);
        if (isset($args['code'])) {
            $this->replace($action, $args['code'], [
                'params' => $meta['params'], 'returns' => $meta['returns'],
                'code_hash' => app(ActionCodeValidator::class)->hashCode($args['code']),
            ]);
        }
        app(ActionController::class)->logAction($old ? 'action.code.updated' : 'create', 'action', $action->id, ['slug' => $action->slug]);

        return $old ?? [];
    }

    public function restore(array $args, array $backup): void
    {
        $action = Action::lockForUpdate()->findOrFail($args['action_id']);
        $this->replace($action, $backup['code'], $backup['attributes']);
        app(ActionController::class)->logAction('restore', 'action', $action->id, ['slug' => $action->slug]);
    }

    // Reading params through the normal controller would load the class into the web process.
    private function replace(Action $action, ?string $code, array $meta): void
    {
        $path = $this->path($action->slug);
        $previous = $this->read($action);
        File::ensureDirectoryExists(dirname($path));
        DB::afterRollBack(static function () use ($path, $previous) {
            if ($previous === null) {
                File::delete($path);
            } else {
                File::replace($path, $previous);
            }
        });
        if ($code === null) {
            File::delete($path);
        } else {
            File::replace($path, $code);
        }
        clearstatcache(true, $path);
        if ($this->read($action) !== $code) {
            throw new ConnectionError('SHARED_INVALID');
        }
        $action->update($meta);
    }
}
