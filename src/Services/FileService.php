<?php

namespace Templite\Cms\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MathiasReker\PhpSvgOptimizer\Exception\InvalidSvgException;
use MathiasReker\PhpSvgOptimizer\RuleSet;
use MathiasReker\PhpSvgOptimizer\SvgOptimizer;
use Templite\Cms\Models\File;
use Templite\Cms\Helpers\StringHelper;
use Templite\Cms\Models\FileFolder;

class FileService
{
    /**
     * Загрузить файл.
     */
    public function upload(UploadedFile $uploadedFile, ?int $folderId = null, string $disk = 'public', ?string $customPath = null): File
    {
        $originalName = $uploadedFile->getClientOriginalName();
        $mime = $uploadedFile->getMimeType();
        $size = $this->isSvg($uploadedFile)
            ? $this->sanitizeSvg($uploadedFile)
            : $uploadedFile->getSize();
        $type = $this->detectType($mime);

        // Генерация уникального пути
        $fileName = Str::uuid() . '.' . $uploadedFile->getClientOriginalExtension();

        if ($customPath) {
            $directory = rtrim($customPath, '/');
            $path = "{$directory}/{$fileName}";
        } else {
            $datePath = date('Y/m/d');
            $directory = "uploads/{$datePath}";
            $path = "{$directory}/{$fileName}";
        }

        // Сохранение на диск
        Storage::disk($disk)->putFileAs(
            $directory,
            $uploadedFile,
            $fileName
        );

        // Извлечение мета-данных для изображений
        $meta = [];
        if ($type === 'image') {
            $meta = $this->extractImageMeta($uploadedFile);
        }

        // Создание записи в БД
        $file = File::create([
            'name' => $originalName,
            'path' => $path,
            'disk' => $disk,
            'size' => $size,
            'mime' => $mime,
            'type' => $type,
            'folder_id' => $folderId,
            'meta' => $meta ?: null,
        ]);

        return $file;
    }

    /**
     * Удалить файл с диска и из БД.
     */
    public function delete(File $file): void
    {
        $file->deleteWithFiles();
    }

    /**
     * Удалить несколько файлов.
     */
    public function deleteMany(array $fileIds): int
    {
        $files = File::whereIn('id', $fileIds)->get();
        $count = 0;

        foreach ($files as $file) {
            $this->delete($file);
            $count++;
        }

        return $count;
    }

    /**
     * Переместить файл в другую папку.
     */
    public function moveToFolder(File $file, ?int $folderId): File
    {
        $file->update(['folder_id' => $folderId]);
        return $file->fresh();
    }

    /**
     * Переместить несколько файлов в папку.
     */
    public function moveManyToFolder(array $fileIds, ?int $folderId): int
    {
        return File::whereIn('id', $fileIds)->update(['folder_id' => $folderId]);
    }

    /**
     * Обновить мета-данные файла (alt, title).
     */
    public function updateMeta(File $file, array $data): File
    {
        $file->update(array_filter([
            'alt' => $data['alt'] ?? null,
            'title' => $data['title'] ?? null,
        ], fn($v) => $v !== null));

        return $file->fresh();
    }

    /**
     * Получить файлы по фильтрам.
     */
    public function getFiles(array $filters = [], int $perPage = 20, int $maxPerPage = 100)
    {
        // Сгенерированные ассистентом картинки ждут подтверждения и не должны
        // попадаться ни в медиабиблиотеке, ни в выдаче инструментов агента.
        $query = File::query()->approved();

        if (!empty($filters['folder_id'])) {
            $query->where('folder_id', $filters['folder_id']);
        } elseif (array_key_exists('folder_id', $filters) && $filters['folder_id'] === null) {
            $query->whereNull('folder_id');
        }

        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (!empty($filters['search'])) {
            $query->where('name', 'like', '%' . StringHelper::escapeLike($filters['search']) . '%');
        }

        return $query->orderByDesc('created_at')->paginate(min($perPage, $maxPerPage));
    }

    /**
     * Создать папку.
     */
    public function createFolder(string $name, ?int $parentId = null): FileFolder
    {
        return FileFolder::create([
            'name' => $name,
            'parent_id' => $parentId,
        ]);
    }

    /**
     * Удалить папку и все файлы внутри.
     */
    public function deleteFolder(FileFolder $folder): void
    {
        // Удаляем все файлы в папке
        $files = File::where('folder_id', $folder->id)->get();
        foreach ($files as $file) {
            $this->delete($file);
        }

        // Удаляем подпапки рекурсивно
        $subfolders = FileFolder::where('parent_id', $folder->id)->get();
        foreach ($subfolders as $subfolder) {
            $this->deleteFolder($subfolder);
        }

        $folder->delete();
    }

    /**
     * Определить тип файла по MIME.
     */
    protected function detectType(string $mime): string
    {
        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }

        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }

        if (in_array($mime, [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain',
            'text/csv',
        ])) {
            return 'document';
        }

        if (in_array($mime, [
            'application/zip',
            'application/x-rar-compressed',
            'application/x-7z-compressed',
            'application/gzip',
        ])) {
            return 'archive';
        }

        return 'other';
    }

    /**
     * Извлечь мета-данные изображения.
     */
    protected function extractImageMeta(UploadedFile $file): array
    {
        $meta = [];

        $imageInfo = @getimagesize($file->getRealPath());
        if ($imageInfo) {
            $meta['width'] = $imageInfo[0];
            $meta['height'] = $imageInfo[1];
        }

        return $meta;
    }

    /**
     * Проверить, является ли загружаемый файл SVG.
     */
    protected function isSvg(UploadedFile $file): bool
    {
        $mime = $file->getMimeType();
        $extension = strtolower($file->getClientOriginalExtension());

        return $mime === 'image/svg+xml' || $extension === 'svg';
    }

    /** Очистить временный файл до сохранения и вернуть размер очищенной версии. */
    protected function sanitizeSvg(UploadedFile $file): int
    {
        $path = $file->getRealPath();
        if ($path === false || ($source = file_get_contents($path)) === false) {
            throw new \RuntimeException('Не удалось прочитать загруженный SVG.');
        }

        // Оптимизация по умолчанию не включает правила безопасности.
        // https://github.com/MathiasReker/php-svg-optimizer#sanitizing-untrusted-svgs
        try {
            $clean = (new SvgOptimizer())
                ->withRuleSets(RuleSet::Security)
                ->optimizeString($source)
                ->getContent();
        } catch (InvalidSvgException $e) {
            throw ValidationException::withMessages(['file' => 'Загрузите корректный SVG-файл.']);
        }

        if (trim($clean) === '' || file_put_contents($path, $clean, LOCK_EX) !== strlen($clean)) {
            throw new \RuntimeException('Не удалось сохранить очищенный SVG.');
        }

        return strlen($clean);
    }
}
