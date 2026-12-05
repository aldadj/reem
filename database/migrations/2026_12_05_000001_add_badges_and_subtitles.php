<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'is_verified')) {
                $table->boolean('is_verified')->default(false);
            }
        });
        Schema::table('videos', function (Blueprint $table) {
            if (!Schema::hasColumn('videos', 'subtitles')) {
                $table->json('subtitles')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('is_verified'));
        Schema::table('videos', fn (Blueprint $t) => $t->dropColumn('subtitles'));
    }
};
