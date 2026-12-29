<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cms_ai_change_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('cms_ai_runs')->cascadeOnDelete();
            $table->string('command_id', 64);
            $table->unique(['run_id', 'command_id']);
            $table->json('base');
            $table->json('changes');
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('page_block_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_ai_change_sets');
    }
};
