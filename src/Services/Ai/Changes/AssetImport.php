<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Templite\Cms\Jobs\ProcessImage;
use Templite\Cms\Models\CmsConfig;
use Templite\Cms\Models\FileFolder;
use Templite\Cms\Models\Library;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Cdnjs\CdnjsClient;
use Templite\Cms\Services\FileService;
use Templite\Cms\Services\LibraryFileSync;

final readonly class AssetImport
{
    public function __construct(private IsolatedTools $workers, private CdnjsClient $catalog) {}

    /** A signed command can only select a public link from the current user message. */
    public static function references(string $message): array
    {
        $links = [];
        if (preg_match('~(?:импорт|загруз|медиатек|скача|добав.*файл|upload|download|import)~iu', $message)) {
            $message = preg_replace_callback('~https://[^\s<>"«»]+~iu', static function ($match) use (&$links) {
                $url = rtrim($match[0], '.,);');
                if (count($links) >= 9 || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)
                    || array_intersect(['fragment', 'port', 'user', 'pass'], array_keys(parse_url($url)))
                    || preg_match('~(?:token|secret|password|signature|api[-_]?key|credential)=~i', $url)) {
                    return $match[0];
                }
                $ref = 'media_ref_'.(count($links) + 1);
                $links[$ref] = $url;

                return $ref;
            }, $message);
        }

        return [$message, $links];
    }

    public function resolve(array $args): array
    {
        $package = $args['package'];
        $version = $args['version'] ?? $this->catalog->package($package)['latest'] ?? null;
        if (! $version || ! AssistantCatalog::valid('search_cdn_libraries', (object) compact('package', 'version'))) {
            throw new ConnectionError('SHARED_INVALID');
        }
        $catalog = $this->catalog->files($package, $version);
        $files = collect($catalog['files'] ?? [])->keyBy('file');
        $names = ($args['files'] ?? []) ?: $files->where('recommended', true)->keys()->all();
        $args = array_replace($args, [
            'slug' => Str::slug($args['slug'] ?? $package), 'version' => $version, 'files' => $names,
            'mode' => $args['mode'] ?? 'link', 'name' => $args['name'] ?? $package,
        ]);
        if (! $names || array_diff($names, $files->keys()->all()) || ! AssistantCatalog::valid('add_cdn_library', (object) $args)) {
            throw new ConnectionError('SHARED_INVALID');
        }

        return $args;
    }

    public function snapshot(array $args): array
    {
        $pages = $before = $state = [];
        if (isset($args['url'])) {
            $folder = isset($args['folder_id']) ? FileFolder::lockForUpdate()->findOrFail($args['folder_id']) : null;
            $target = 'Медиатека · '.($folder?->name ?? 'Корень');
            $state = $folder?->getRawOriginal();
        } else {
            if (Library::whereSlug($args['slug'])->lockForUpdate()->exists()) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            $target = 'cdnjs · '.$args['package'].' '.$args['version'];
            $before = ['source' => 'cdnjs.cloudflare.com', 'attached' => false];
        }
        $revision = hash('sha256', serialize([$state, $args]));

        return compact('revision', 'target', 'pages', 'before');
    }

    private function bytes(string $kind, string $url): string
    {
        $reply = $this->workers->request('fetch', compact('kind', 'url'));
        $content = base64_decode($reply['body'] ?? '', true);
        if (empty($reply['ok']) || ! $content || strlen($content) > 10485760) {
            throw new ConnectionError('IMPORT_REJECTED');
        }

        return $content;
    }

    private function upload(string $content, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cms-');
        if (! $path || file_put_contents($path, $content) !== strlen($content)) {
            throw new ConnectionError('IMPORT_REJECTED');
        }

        return new UploadedFile($path, $name, test: true);
    }

    public function media(array $args): array
    {
        $bytes = $this->bytes('media', $args['url']);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $extension = match ($mime) {
            'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp',
            'image/avif' => 'avif', 'application/pdf' => 'pdf', 'video/mp4' => 'mp4', 'audio/mpeg' => 'mp3',
            'video/webm' => 'webm', 'audio/ogg' => 'ogg', default => throw new ConnectionError('IMPORT_REJECTED'),
        };
        $allowed = CmsConfig::getValue('allowed_file_extensions');
        $types = $allowed ? array_map('trim', explode(',', strtolower($allowed))) : collect(config('cms.allowed_file_types', []))->flatten()->values()->all();
        if (($types && ! in_array($extension, $types, true)) || strlen($bytes) > config('cms.max_upload_size', 10) * 1048576) {
            throw new ConnectionError('IMPORT_REJECTED');
        }
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesizefromstring($bytes);
            if (! $size || $size['mime'] !== $mime || $size[0] * $size[1] > 40000000) {
                throw new ConnectionError('IMPORT_REJECTED');
            }
        }
        $name = basename(parse_url($args['url'], PHP_URL_PATH) ?? 'file');
        $upload = $this->upload($bytes, (Str::slug(pathinfo($name, PATHINFO_FILENAME)) ?: 'file').'.'.$extension);
        try {
            $file = app(FileService::class)->upload($upload, $args['folder_id'] ?? null);
            DB::afterRollBack(static fn () => Storage::disk('public')->delete($file->path));
            if (! Storage::disk('public')->exists($file->path)) {
                throw new ConnectionError('IMPORT_REJECTED');
            }
            if (isset($args['name'])) {
                $file->update(['name' => $args['name']]);
            }
            if ($file->isImage()) {
                ProcessImage::dispatch($file->id)->afterCommit();
            }

            return ['file_id' => $file->id];
        } finally {
            @unlink($upload->getPathname());
        }
    }

    public function library(array $args): array
    {
        $catalog = collect($this->catalog->files($args['package'], $args['version'])['files'] ?? [])->keyBy('file');
        $rows = [];
        try {
            foreach ($args['files'] as $name) {
                $meta = $catalog->get($name);
                $url = $this->catalog->fileUrl($args['package'], $args['version'], $name);
                if (! $meta || $meta['url'] !== $url || ! in_array($meta['type'], ['js', 'css'], true)) {
                    throw new ConnectionError('IMPORT_REJECTED');
                }
                $row = ['type' => $meta['type'], 'version' => $args['version']];
                if ($args['mode'] === 'link') {
                    $rows[] = $row + ['source' => 'cdn', 'url' => $url];

                    continue;
                }
                $bytes = $this->bytes('cdn', $url);
                if (! empty($meta['sri'])) {
                    [$algo,$expected] = explode('-', $meta['sri'], 2) + [1 => ''];
                    if (! in_array($algo, ['sha256', 'sha384', 'sha512'], true) || ! hash_equals($expected, base64_encode(hash($algo, $bytes, true)))) {
                        throw new ConnectionError('IMPORT_REJECTED');
                    }
                }
                $rows[] = $row + ['source' => 'local', 'upload' => $this->upload($bytes, basename($name))];
            }
            $library = Library::create(['name' => $args['name'], 'slug' => $args['slug'], 'sort_order' => 0, 'active' => true]);
            app(LibraryFileSync::class)->sync($library, $rows);
            $paths = $library->files()->where('source', 'local')->pluck('path')->all();
            if ($paths) {
                DB::afterRollBack(static fn () => Storage::disk('public')->delete($paths));
            }

            return ['library_id' => $library->id];
        } finally {
            foreach ($rows as $row) {
                if (isset($row['upload'])) {
                    @unlink($row['upload']->getPathname());
                }
            }
        }
    }
}
