<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Templite\Cms\Services\CacheManager;
use Throwable;

/** Файловый или внешний кеш предпросмотра живёт вне транзакции страницы. */
final class DraftCleanup
{
    public function schedule(int $blockId): void
    {
        DB::table('cms_ai_draft_cleanup')->insert(['page_block_id' => $blockId, 'created_at' => now()]);
        DB::afterCommit(fn () => $this->forget($blockId));
    }

    public function sweep(): void
    {
        DB::table('cms_ai_draft_cleanup')->orderBy('page_block_id')
            ->eachById(fn ($row) => $this->forget($row->page_block_id), 100, 'page_block_id');
    }

    private function forget(int $blockId): void
    {
        try {
            if (app(CacheManager::class)->forgetRemovedBlock($blockId)) {
                DB::table('cms_ai_draft_cleanup')->where('page_block_id', $blockId)->delete();

                return;
            }
        } catch (Throwable) {
            // Следующая попытка сбросит только версию кеша. Содержимое подключения не логируем.
        }
        Log::warning('Не удалось сбросить кеш удалённого черновика.', ['page_block_id' => $blockId]);
    }
}
