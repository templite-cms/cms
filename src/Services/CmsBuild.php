<?php

namespace Templite\Cms\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class CmsBuild
{
    private const SOURCE = __DIR__.'/../../dist/build';

    private const ASSETS = __DIR__.'/../../resources/upgrade/v3-assets.json';

    public function preflight(): void
    {
        foreach (['build', 'build/assets', 'vendor', 'vendor/cms'] as $directory) {
            if (is_link(public_path($directory))) {
                throw new RuntimeException("Публикация через ссылку public/{$directory} запрещена.");
            }
        }
        $manifest = public_path('build/manifest.json');
        if (is_link($manifest)) {
            throw new RuntimeException('Обнаружена символическая ссылка на манифест.');
        }

        if (is_file($manifest)) {
            $entries = json_decode(File::get($manifest), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($entries)) {
                throw new RuntimeException('Некорректный манифест public/build.');
            }
            $cms = false;
            foreach ($entries as $key => $entry) {
                if (empty($entry['isEntry'])) {
                    continue;
                }
                if (! preg_match('~^(?:packages|vendor)/templite/(?:cms|shop)/resources/~', $key)) {
                    throw new RuntimeException('В public/build есть сборка сайта. Разделите каталоги сборок до обновления.');
                }
                $cms = $cms || str_contains($key, '/templite/cms/');
            }
            if (! $cms) {
                throw new RuntimeException('Не удалось определить владельца public/build/manifest.json.');
            }
        }

        $catalog = $this->catalog();
        foreach ($this->files() as $destination => $source) {
            if (is_link($destination)) {
                throw new RuntimeException('Ресурс CMS заменён символической ссылкой.');
            }
            if (dirname($destination) === public_path('build/assets') && is_file($destination)
                && ! File::hasSameHash($source, $destination)
                && ! $this->isReleasedAsset($destination, $catalog)) {
                throw new RuntimeException('Сохраните изменённый файл перед обновлением — '.basename($source));
            }
        }
    }

    /** Laravel may report success even when a publish tag has no registered source. */
    public function verifyPublished(): void
    {
        foreach ($this->files() as $destination => $source) {
            if (! is_file($destination) || ! File::hasSameHash($source, $destination)) {
                throw new RuntimeException('Проверьте публикацию ресурса '.basename($source));
            }
        }
    }

    public function removeObsoleteAssets(): int
    {
        $current = array_map(fn ($file) => $file->getFilename(), File::files(self::SOURCE.'/assets'));

        return $this->cleanup($this->catalog(), $current);
    }

    /** Only delete unmodified files from published releases, never paths from the site's manifest. */
    public function cleanup(array $catalog, array $current): int
    {
        $count = 0;
        foreach (array_diff(array_keys($catalog), $current) as $name) {
            if (! preg_match('/\A[a-zA-Z0-9._-]+\.(?:css|js)\z/', $name)) {
                continue;
            }

            $file = public_path('build/assets/'.$name);
            if (is_link($file) || ! is_file($file) || ! $this->isReleasedAsset($file, $catalog)) {
                continue;
            }
            if (! File::delete($file)) {
                throw new RuntimeException("Не удалось удалить прежний ресурс {$name}.");
            }
            $count++;
        }

        return $count;
    }

    private function catalog(): array
    {
        return json_decode(File::get(self::ASSETS), true, flags: JSON_THROW_ON_ERROR);
    }

    private function isReleasedAsset(string $file, array $catalog): bool
    {
        return in_array(hash_file('sha256', $file), $catalog[basename($file)] ?? [], true);
    }

    private function files(): iterable
    {
        if (! is_file(self::SOURCE.'/manifest.json')) {
            throw new RuntimeException('В пакете CMS нет манифеста сборки.');
        }
        foreach ([self::SOURCE => 'build', __DIR__.'/../../public' => 'vendor/cms'] as $source => $folder) {
            foreach (File::allFiles($source) as $file) {
                yield public_path($folder.'/'.$file->getRelativePathname()) => $file->getPathname();
            }
        }
    }
}
