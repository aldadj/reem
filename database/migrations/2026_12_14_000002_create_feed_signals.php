<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Mesures de chaque vidéo (une ligne par vidéo)
        Schema::create('video_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('video_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('impressions')->default(0);   // fois où elle a été montrée à quelqu'un
            $table->unsignedBigInteger('watch_ms')->default(0);   // temps regardé cumulé (plafonné à 2x la durée par visionnage)
            $table->unsignedBigInteger('duration_ms')->default(0); // somme des durées des visionnages (pour le taux)
            $table->unsignedInteger('completions')->default(0);   // regardées à 90 % ou plus
            $table->unsignedInteger('quick_skips')->default(0);   // quittées en moins de 1,5 s
            $table->timestamps();
        });

        // Goûts de chaque utilisateur : affinité avec un créateur ('author') ou un hashtag ('tag')
        Schema::create('user_affinities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('item', 64);
            $table->float('score')->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->unique(['user_id', 'kind', 'item']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_affinities');
        Schema::dropIfExists('video_stats');
    }
};
