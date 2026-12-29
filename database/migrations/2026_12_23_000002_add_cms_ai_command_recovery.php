<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cms_ai_command_results', function (Blueprint $table) {
            $table->foreignId('run_id')->constrained('cms_ai_runs')->cascadeOnDelete();
            $table->string('command_id', 64);
            $table->string('name', 64);
            $table->string('fingerprint', 64);
            $table->json('result');
            $table->timestamp('created_at');
            $table->primary(['run_id', 'command_id']);
            // В профиле cms-1 каждое действие выполняется ровно на одном шаге.
            $table->unique(['run_id', 'name']);
        });
        Schema::table('cms_ai_change_sets', function (Blueprint $table) {
            $table->json('recovery')->nullable();
        });
        // Очистка переживает удаление чата. Никаких путей и URL из ответа модели.
        Schema::create('cms_ai_draft_cleanup', function (Blueprint $table) {
            $table->unsignedBigInteger('page_block_id')->primary();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_ai_draft_cleanup');
        Schema::table('cms_ai_change_sets', function (Blueprint $table) {
            $table->dropColumn('recovery');
        });
        Schema::dropIfExists('cms_ai_command_results');
    }
};
