<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cms_ai_budget_drafts', function (Blueprint $table) {
            $table->foreignId('manager_id')->constrained('managers')->cascadeOnDelete();
            $table->char('scope', 64);
            $table->string('kind', 12);
            $table->json('parameters');
            $table->timestamp('updated_at');
            $table->primary(['manager_id', 'scope', 'kind'], 'cms_ai_budget_drafts_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_ai_budget_drafts');
    }
};
