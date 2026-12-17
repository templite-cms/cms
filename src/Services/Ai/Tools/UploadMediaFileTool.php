<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Templite\Cms\Http\Controllers\Api\MediaController;
use Templite\Cms\Jobs\ProcessImage;
use Templite\Cms\Models\File;
use Templite\Cms\Services\Ai\EditorContext;

class UploadMediaFileTool implements Tool
{
    use ChecksManagerPermission;

    private const TYPES = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'webp' => 'image/webp', 'gif' => 'image/gif',
        'mp4' => 'video/mp4', 'webm' => 'video/webm',
    ];

    public function name(): string
    {
        return 'upload_media_file';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'filename' => ['type' => 'string', 'description' => 'Имя файла без каталогов внутри TEMPLITE_UPLOAD_DIR.'],
                'folder_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Папка медиатеки, по умолчанию корень.'],
            ],
            'required' => ['filename'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('media.upload')) {
            return $denied;
        }

        // Локальное имя обрабатывает прокси. Шлюз принимает только multipart.
        $input = validator($args, [
            'file' => ['required', 'file', 'max:'.(1024 * (int) config('cms.max_upload_size', 10))],
            'sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'folder_id' => 'nullable|integer|exists:file_folders,id',
        ])->validate();
        $upload = $input['file'];
        if (!$upload instanceof UploadedFile || !$upload->isValid()) {
            return ['error' => 'invalid_file'];
        }
        $name = $upload->getClientOriginalName();
        $mime = self::TYPES[strtolower($upload->getClientOriginalExtension())] ?? null;
        if (!$mime || !preg_match('/^[\pL\pN][\pL\pN _.-]{0,180}$/uD', $name)
            || $mime !== $upload->getMimeType() || (str_starts_with($mime, 'image/') && !@getimagesize($upload->getPathname()))) {
            return ['error' => 'type_not_allowed'];
        }
        $hash = hash_file('sha256', $upload->getPathname());
        if (!hash_equals($input['sha256'], $hash)) {
            return ['error' => 'checksum_mismatch'];
        }
        $folder = isset($input['folder_id']) ? (int) $input['folder_id'] : null;

        return Cache::lock('cms:mcp:media:'.$hash, 120)->get(function () use ($upload, $name, $folder, $hash) {
            // После обрыва связи повтор возвращает только точное совпадение в той же папке.
            foreach (File::where('disk', 'public')->where('folder_id', $folder)->where('name', $name)
                ->where('size', $upload->getSize())->get() as $existing) {
                if ($this->matches($existing, $hash)) {
                    return $this->result($existing, $hash, 'existing');
                }
            }

            // Тот же контроль расширений, лимиты, журнал и публичный диск, что и в админке.
            $request = Request::create('/api/cms/media/upload', 'POST', ['folder_id' => $folder], [], ['file' => $upload]);
            $request->setUserResolver(fn () => $this->currentManager());
            $response = app(MediaController::class)->upload($request)->getData(true);
            $file = File::find($response['data']['id'] ?? null);
            if (!$file || !$this->matches($file, $hash)) {
                return ['error' => 'upload_failed'];
            }
            if ($file->isImage()) {
                ProcessImage::dispatch($file->id)->afterCommit();
            }
            return $this->result($file, $hash, 'uploaded');
        }) ?: ['error' => 'media_busy'];
    }

    private function matches(File $file, string $hash): bool
    {
        $stream = Storage::disk('public')->readStream($file->path);
        if (!is_resource($stream)) {
            return false;
        }
        try {
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $stream);
            return hash_equals($hash, hash_final($ctx));
        } finally {
            fclose($stream);
        }
    }

    private function result(File $file, string $hash, string $status): array
    {
        return [
            'status' => $status, 'file_id' => $file->id, 'name' => $file->name,
            'url' => $file->url, 'mime' => $file->mime, 'size' => $file->size, 'sha256' => $hash,
        ];
    }
}
