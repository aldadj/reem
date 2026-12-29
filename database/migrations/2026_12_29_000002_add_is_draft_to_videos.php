<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('videos', 'is_draft')) {
            Schema::table('videos', fn (Blueprint $table) => $table->boolean('is_draft')->default(false));
        }
    }

    public function down(): void
    {
        Schema::table('videos', fn (Blueprint $table) => $table->dropColumn('is_draft'));
    }
};
