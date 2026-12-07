<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('artists', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // futur espace REEM ARTIST
            $t->string('name');
            $t->string('slug')->unique();
            $t->text('bio')->nullable();
            $t->string('avatar_url', 500)->nullable();
            $t->string('country', 2)->nullable();
            $t->boolean('is_verified')->default(false);
            $t->string('status', 20)->default('approved'); // pending | approved | rejected
            $t->string('provider', 30)->nullable();
            $t->string('external_id', 60)->nullable();
            $t->timestamps();
            $t->unique(['provider', 'external_id']);
            $t->index('name');
        });

        Schema::create('music_genres', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('jamendo_tags')->nullable(); // étiquettes Jamendo séparées par des virgules
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('music_albums', function (Blueprint $t) {
            $t->id();
            $t->foreignId('artist_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('cover_url', 500)->nullable();
            $t->string('type', 20)->default('album'); // album | single | ep
            $t->date('released_at')->nullable();
            $t->string('provider', 30)->nullable();
            $t->string('external_id', 60)->nullable();
            $t->timestamps();
            $t->unique(['provider', 'external_id']);
        });

        Schema::create('music_tracks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('artist_id')->constrained()->cascadeOnDelete();
            $t->foreignId('album_id')->nullable()->constrained('music_albums')->nullOnDelete();
            $t->foreignId('genre_id')->nullable()->constrained('music_genres')->nullOnDelete();
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete(); // dépôt d'un artiste
            $t->string('title');
            $t->string('cover_url', 500)->nullable();
            $t->unsignedInteger('duration_seconds')->default(0);
            $t->string('provider', 30)->nullable();
            $t->string('external_id', 60)->nullable();
            $t->text('source_audio_url')->nullable();
            $t->json('waveform')->nullable();
            // draft | pending | published | rejected | disabled
            $t->string('status', 20)->default('pending');
            $t->boolean('is_active')->default(true);
            $t->string('disabled_reason')->nullable();
            $t->unsignedInteger('popularity')->default(0);
            $t->unsignedInteger('play_count')->default(0);
            $t->unsignedInteger('usage_count')->default(0);
            $t->date('released_at')->nullable();
            $t->timestamps();
            $t->unique(['provider', 'external_id']);
            $t->index(['status', 'is_active']);
            $t->index('title');
            $t->index('released_at');
            $t->index('usage_count');
            $t->index('popularity');
        });

        Schema::create('music_licenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('music_track_id')->constrained()->cascadeOnDelete();
            $t->string('type', 40);                      // cc-by, cc-by-sa, label, artist, ...
            $t->string('status', 20)->default('active'); // active | pending | expired | revoked
            $t->string('licensor')->nullable();          // label, distributeur ou artiste qui accorde la licence
            $t->json('rights_holders')->nullable();      // ayants droit : [{"name":"..","role":"..","share":50}]
            $t->json('territories')->nullable();         // ["BF","CI"] ; null = monde entier
            $t->json('allowed_uses')->nullable();        // ["video_sync","distribution"]
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('ends_at')->nullable();
            $t->unsignedSmallInteger('max_clip_seconds')->nullable();
            $t->text('restrictions')->nullable();
            $t->string('source_url', 500)->nullable();   // preuve : page / contrat
            $t->string('reference')->nullable();
            $t->timestamps();
            $t->index(['music_track_id', 'status']);
        });

        Schema::create('music_favorites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('music_track_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'music_track_id']);
        });

        Schema::create('music_usages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('music_track_id')->constrained()->cascadeOnDelete();
            $t->foreignId('video_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('start_ms')->default(0);
            $t->unsignedInteger('end_ms')->default(0);
            $t->timestamps();
            $t->index(['music_track_id', 'created_at']);
        });

        Schema::table('videos', function (Blueprint $t) {
            $t->foreignId('music_track_id')->nullable()->constrained('music_tracks')->nullOnDelete();
            $t->string('music_title')->nullable();
            $t->string('music_artist')->nullable();
            $t->string('music_cover', 500)->nullable();
            $t->unsignedInteger('music_start_ms')->nullable();
            $t->unsignedInteger('music_end_ms')->nullable();
            $t->decimal('music_volume', 3, 2)->nullable();
            $t->decimal('original_volume', 3, 2)->nullable();
        });

        $genres = [
            ['Afrobeats', 'afrobeats', 'afrobeat,afrobeats'],
            ['Rap', 'rap', 'rap,hiphop'],
            ['Gospel', 'gospel', 'gospel'],
            ['Afro-pop', 'afro-pop', 'afropop,afro-pop'],
            ['Romance', 'romance', 'romantic,love'],
            ['Musiques africaines', 'africaine', 'african,africa'],
            ['Musiques burkinabè', 'burkinabe', 'burkina,burkinabe'],
        ];
        foreach ($genres as $i => [$name, $slug, $tags]) {
            DB::table('music_genres')->insert([
                'name' => $name, 'slug' => $slug, 'jamendo_tags' => $tags,
                'sort_order' => $i, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $t) {
            $t->dropConstrainedForeignId('music_track_id');
            $t->dropColumn(['music_title', 'music_artist', 'music_cover', 'music_start_ms', 'music_end_ms', 'music_volume', 'original_volume']);
        });
        foreach (['music_usages', 'music_favorites', 'music_licenses', 'music_tracks', 'music_albums', 'music_genres', 'artists'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
