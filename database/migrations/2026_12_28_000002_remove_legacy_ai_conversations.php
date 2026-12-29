<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // В ранних версиях Templite AI у диалогов тоже заполнялись model и
            // image_model. Подключение закрепляется за ходом ещё до выдачи разрешения.
            $legacy = DB::table('cms_ai_runs')->whereNull('connection_id')->orWhere('connection_id', '');

            // У правок редактора ON DELETE SET NULL. Убираем их до удаления ходов,
            // чтобы отложенная команда из старого чата не попала в редактор.
            DB::table('cms_ai_editor_ops')->whereIn('run_id', (clone $legacy)->select('id'))->delete();
            $legacy->delete();

            // Каскад включает переписку до появления таблицы ходов и пустые чаты.
            DB::table('cms_ai_chat_sessions')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cms_ai_runs')
                    ->whereColumn('session_id', 'cms_ai_chat_sessions.id'))
                ->delete();

            // В смешанном диалоге сохраняем обе стороны каждого хода Templite AI.
            $orphans = DB::table('cms_ai_chat_messages');
            foreach (['message_id', 'assistant_message_id'] as $column) {
                $orphans->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cms_ai_runs')
                    ->whereColumn('session_id', 'cms_ai_chat_messages.session_id')
                    ->whereColumn($column, 'cms_ai_chat_messages.id'));
            }

            // Заголовок мог быть взят из первого сообщения прежнего провайдера.
            DB::table('cms_ai_chat_sessions')->whereIn('id', (clone $orphans)->select('session_id'))
                ->select('id')->eachById(function ($session) {
                    $first = DB::table('cms_ai_runs')->where('session_id', $session->id)->orderBy('id')->value('message_id');
                    $text = DB::table('cms_ai_chat_messages')->where('id', $first)->value('content');
                    DB::table('cms_ai_chat_sessions')->where('id', $session->id)
                        ->update(['title' => mb_substr(trim((string) $text), 0, 60)]);
                });

            $orphans->delete();
        });
    }

    /** Удалённая переписка не восстанавливается при откате схемы. */
    public function down(): void {}
};
