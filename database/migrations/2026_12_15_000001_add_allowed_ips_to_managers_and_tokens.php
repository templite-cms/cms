<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['managers', 'personal_access_tokens'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('allowed_ips')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['personal_access_tokens', 'managers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('allowed_ips');
            });
        }
    }
};
