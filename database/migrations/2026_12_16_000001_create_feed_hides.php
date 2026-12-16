<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('feed_hides')) {
            Schema::create('feed_hides', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('kind', 10); // video | creator
                $table->unsignedBigInteger('target_id');
                $table->timestamp('created_at')->nullable();
                $table->unique(['user_id', 'kind', 'target_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_hides');
    }
};
