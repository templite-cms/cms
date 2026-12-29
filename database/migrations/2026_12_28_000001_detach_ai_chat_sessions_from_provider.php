<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'cms_ai_chat_sessions';

    private const COLUMNS = [
        'key_id', 'model', 'image_model', 'summary', 'summarized_until_message_id',
        'last_prompt_tokens', 'last_prompt_chars',
    ];

    public function up(): void
    {
        // При пересборке родительской таблицы SQLite должен иметь возможность
        // временно отключить внешние ключи, иначе удалятся все сообщения.
        if (DB::getDriverName() === 'sqlite' && DB::transactionLevel() > 0) {
            throw new RuntimeException('Обновляйте схему чатов SQLite вне внешней транзакции.');
        }

        // В MySQL удаление внешнего ключа и колонок фиксируется по отдельности.
        foreach (Schema::getForeignKeys(self::TABLE) as $foreign) {
            if ($foreign['columns'] === ['key_id']) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropForeign(['key_id']));
            }
        }

        $columns = array_intersect(self::COLUMNS, Schema::getColumnListing(self::TABLE));
        if ($columns) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn(array_values($columns)));
        }
    }

    /** Откат возвращает пустые поля без привязки диалогов к прежним ключам. */
    public function down(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->foreignId('key_id')->nullable()->constrained('cms_ai_keys')->nullOnDelete();
            $table->string('model', 120)->nullable();
            $table->string('image_model', 120)->nullable();
            $table->longText('summary')->nullable();
            $table->unsignedBigInteger('summarized_until_message_id')->nullable();
            $table->unsignedInteger('last_prompt_tokens')->nullable();
            $table->unsignedInteger('last_prompt_chars')->nullable();
        });
    }
};
