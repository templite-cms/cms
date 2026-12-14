<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('template_pages', function (Blueprint $table) {
            $table->text('description')->nullable();
        });
        Schema::table('block_types', function (Blueprint $table) {
            $table->string('icon')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('block_types', function (Blueprint $table) {
            $table->dropColumn('icon');
        });
        Schema::table('template_pages', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
