<?php

namespace Templite\Cms\Console\Commands;

use Illuminate\Console\Command;
use RuntimeException;
use Templite\Cms\Services\CmsBuild;
use Throwable;

class CmsUpdateCommand extends Command
{
    protected $signature = 'cms:update
        {--skip-migrate : Не запускать миграции}';

    protected $description = 'Обновление CMS после composer update: миграции и публикация ресурсов';

    public function handle(CmsBuild $build): int
    {
        try {
            $build->preflight();

            if (! $this->option('skip-migrate')) {
                $this->runStep('migrate', ['--force' => true]);
            }
            foreach (['cms-assets', 'cms-build'] as $tag) {
                $this->runStep('vendor:publish', ['--tag' => $tag, '--force' => true]);
            }

            $build->verifyPublished();
            $removed = $build->removeObsoleteAssets();
        } catch (Throwable $e) {
            $this->error('Обновление прервано. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Удалено устаревших ресурсов CMS — {$removed}.");
        $this->info('Templite CMS успешно обновлена!');

        return self::SUCCESS;
    }

    private function runStep(string $command, array $arguments): void
    {
        $step = $arguments['--tag'] ?? $command;
        $this->line("Выполняется {$step}…");
        if ($this->callSilent($command, $arguments) !== self::SUCCESS) {
            throw new RuntimeException("Ошибка выполнения {$step}.");
        }
    }
}
