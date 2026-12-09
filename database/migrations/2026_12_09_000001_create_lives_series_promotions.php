<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('title')->nullable();
            $table->string('room')->unique();
            $table->string('status', 16)->default('live'); // live | ended
            $table->unsignedInteger('viewer_count')->default(0);
            $table->unsignedInteger('peak_viewers')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_ping_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'last_ping_at']);
        });

        // Mini-drama : une série = une saison publiée EN BLOC (tous les épisodes d'un coup)
        Schema::create('series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('cover_path')->nullable();
            $table->unsignedSmallInteger('season_number')->default(1);
            $table->string('status', 16)->default('draft'); // draft | published
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('views_count')->default(0);
            $table->timestamps();
            $table->index(['status', 'published_at']);
        });

        Schema::create('series_episodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('series_id')->constrained('series')->onDelete('cascade');
            $table->unsignedSmallInteger('number');
            $table->string('title')->nullable();
            $table->string('video_path');
            $table->string('thumbnail_path')->nullable();
            $table->unsignedSmallInteger('duration_seconds')->default(0);
            $table->timestamps();
            $table->unique(['series_id', 'number']);
        });

        Schema::create('promotion_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('video_id')->nullable();
            $table->unsignedInteger('budget')->default(0); // en F CFA
            $table->unsignedSmallInteger('days')->default(3);
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_requests');
        Schema::dropIfExists('series_episodes');
        Schema::dropIfExists('series');
        Schema::dropIfExists('lives');
    }
};
