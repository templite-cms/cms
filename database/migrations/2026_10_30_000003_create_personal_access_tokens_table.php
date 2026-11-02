<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Таблица токенов Sanctum (API-токены и MCP-токены менеджеров).
 *
 * Свежий Laravel её не создаёт (это делает install:api), а Docker-установка
 * миграцию Sanctum не публикует — без таблицы падают страницы токенов и MCP.
 * Если приложение уже создало таблицу своей миграцией — ничего не делаем.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personal_access_tokens')) {
            return;
        }

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Таблица могла быть создана приложением — не удаляем
    }
};
