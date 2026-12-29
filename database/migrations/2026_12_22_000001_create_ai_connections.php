<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cms_ai_connections', function (Blueprint $table) {
            $table->string('connection_id', 64)->primary();
            $table->string('name', 80);
            $table->text('ciphertext');
            $table->unsignedInteger('key_version');
            $table->boolean('activated')->default(false);
            $table->timestamps();
        });

        Schema::create('cms_ai_connection_access', function (Blueprint $table) {
            $table->string('connection_id', 64);
            $table->foreign('connection_id')->references('connection_id')->on('cms_ai_connections')->cascadeOnDelete();
            $table->foreignId('manager_id')->constrained('managers')->cascadeOnDelete();
            $table->primary(['connection_id', 'manager_id']);
        });

        Schema::table('cms_ai_runs', function (Blueprint $table) {
            $table->string('connection_id', 64)->nullable();
            $table->string('connection_mode', 8)->nullable();
            $table->string('remote_run_id', 64)->nullable()->unique();
        });

        // Остаётся доступной для отмены после каскадного удаления менеджера или диалога.
        Schema::create('cms_ai_run_grants', function (Blueprint $table) {
            $table->unsignedBigInteger('run_id')->primary();
            $table->unsignedBigInteger('manager_id')->index();
            $table->string('device', 64)->index();
            $table->string('connection_id', 64)->index();
            $table->string('remote_run_id', 64)->unique();
            $table->text('ciphertext');
            $table->timestamp('expires_at')->index();
            $table->string('closing', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_ai_run_grants');
        Schema::table('cms_ai_runs', function (Blueprint $table) {
            $table->dropUnique(['remote_run_id']);
            $table->dropColumn(['connection_id', 'connection_mode', 'remote_run_id']);
        });
        Schema::dropIfExists('cms_ai_connection_access');
        Schema::dropIfExists('cms_ai_connections');
    }
};
