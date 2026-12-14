<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape A du moteur de recommandation : événements de visionnage + compteurs par vidéo.
 * Compatible PostgreSQL (Neon) et MySQL. Ne casse rien si les tables du brouillon précédent existent déjà.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('video_stats')) {
            Schema::create('video_stats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('video_id')->unique()->constrained()->cascadeOnDelete();
                $table->unsignedInteger('impressions')->default(0);
                $table->unsignedBigInteger('watch_ms')->default(0);
                $table->unsignedBigInteger('duration_ms')->default(0);
                $table->unsignedInteger('completions')->default(0);
                $table->unsignedInteger('quick_skips')->default(0);
                $table->timestamps();
            });
        }
        Schema::table('video_stats', function (Blueprint $table) {
            if (!Schema::hasColumn('video_stats', 'qualified_views')) {
                $table->unsignedInteger('qualified_views')->default(0); // vues comptées selon la règle officielle
            }
            if (!Schema::hasColumn('video_stats', 'replays')) {
                $table->unsignedInteger('replays')->default(0);          // relectures
            }
            if (!Schema::hasColumn('video_stats', 'shares')) {
                $table->unsignedInteger('shares')->default(0);           // ouvertures du menu Partager
            }
        });

        if (!Schema::hasTable('user_affinities')) {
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

        if (!Schema::hasTable('viewer_events')) {
            Schema::create('viewer_events', function (Blueprint $table) {
                $table->id();
                $table->string('uid', 40)->unique();            // identifiant envoyé par l'app : évite les doublons
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('device_hash', 40)->nullable();  // visiteur anonyme : empreinte de l'appareil
                $table->unsignedBigInteger('video_id');
                $table->string('type', 10);                     // watch | share
                $table->unsignedInteger('watched_ms')->default(0);
                $table->unsignedInteger('duration_ms')->default(0);
                $table->unsignedSmallInteger('replays')->default(0);
                $table->timestamp('created_at')->nullable();
                $table->index(['video_id', 'type']);
                $table->index(['user_id', 'created_at']);
                $table->index('created_at');                    // purge des vieux événements
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('viewer_events');
    }
};
