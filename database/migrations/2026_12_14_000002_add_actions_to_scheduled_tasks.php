<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cms_scheduled_tasks', function (Blueprint $table) {
            $table->foreignId('action_id')->nullable()->constrained('actions')->restrictOnDelete();
            $table->foreignId('queue_id')->nullable()->constrained('cms_queues')->restrictOnDelete();
            $table->json('action_params')->nullable();
        });
    }

    public function down(): void
    {
        // Старая версия планировщика умеет выполнять только команды Artisan.
        DB::table('cms_scheduled_tasks')->whereNotNull('action_id')->update(['is_active' => false]);
        Schema::table('cms_scheduled_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('action_id');
            $table->dropConstrainedForeignId('queue_id');
            $table->dropColumn('action_params');
        });
    }
};
