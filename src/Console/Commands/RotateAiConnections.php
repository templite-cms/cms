<?php

namespace Templite\Cms\Console\Commands;

use Illuminate\Console\Command;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\SharedConnections;

final class RotateAiConnections extends Command
{
    protected $signature = 'cms:ai-rotate';

    protected $description = 'Перешифровать общие подключения Templite AI новым мастер-ключом';

    public function handle(SharedConnections $connections): int
    {
        try {
            $count = $connections->rotate();
        } catch (ConnectionError $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Перешифровано подключений — $count.");

        return self::SUCCESS;
    }
}
