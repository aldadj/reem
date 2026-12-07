<?php

namespace App\Console\Commands;

use App\Models\Artist;
use App\Models\MusicAlbum;
use App\Models\MusicGenre;
use App\Models\MusicLicense;
use App\Models\MusicTrack;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Importe dans la base de REEM un catalogue Jamendo (Creative Commons) AVEC sa licence enregistrée.
 *   php artisan music:sync-jamendo            (populaires + une passe par genre)
 *   php artisan music:sync-jamendo --limit=100
 *
 * Par défaut, les licences « NonCommercial » et « NoDerivatives » sont REFUSÉES (voir config/music.php).
 * Jamendo reste soumis à ses propres conditions : vérifie-les pour un usage commercial.
 */
class SyncJamendo extends Command
{
    protected $signature = 'music:sync-jamendo {--limit=60 : morceaux par requête (max 200)} {--genre= : un seul genre (slug)}';
    protected $description = 'Importe des morceaux Jamendo sous licence Creative Commons dans REEM MUSIC';

    public function handle(): int
    {
        $clientId = config('music.jamendo_client_id');
        if (!$clientId) {
            $this->error('JAMENDO_CLIENT_ID manquant dans .env');
            return self::FAILURE;
        }
        $limit = max(10, min((int) $this->option('limit'), 200));

        $queries = [['label' => 'populaires', 'genre' => null, 'params' => ['order' => 'popularity_month']]];
        $genres = MusicGenre::where('is_active', true)->when($this->option('genre'), fn ($q, $s) => $q->where('slug', $s))->get();
        foreach ($genres as $g) {
            if (!$g->jamendo_tags) {
                continue;
            }
            $queries[] = ['label' => $g->name, 'genre' => $g, 'params' => ['order' => 'popularity_month', 'fuzzytags' => str_replace(',', '+', $g->jamendo_tags)]];
        }
        if ($this->option('genre')) {
            array_shift($queries);
        }

        $imported = 0;
        $skipped = 0;
        foreach ($queries as $q) {
            $r = Http::timeout(30)->acceptJson()->get('https://api.jamendo.com/v3.0/tracks/', array_merge([
                'client_id' => $clientId, 'format' => 'json', 'limit' => $limit, 'audioformat' => 'mp32',
                'imagesize' => 300, 'audiodlallowed' => 'true', 'include' => 'musicinfo',
            ], $q['params']));
            if (!$r->ok()) {
                $this->warn("{$q['label']} : réponse {$r->status()}");
                continue;
            }
            foreach ($r->json('results') ?? [] as $t) {
                if ($this->import($t, $q['genre'])) {
                    $imported++;
                } else {
                    $skipped++;
                }
            }
            $this->line("{$q['label']} : ok");
        }

        Cache::flush(); // les listes en cache sont recalculées
        $this->info("Importés / mis à jour : {$imported} · ignorés (licence ou données) : {$skipped}");
        return self::SUCCESS;
    }

    private function licenseAccepted(?string $url): bool
    {
        $url = strtolower((string) $url);
        if ($url === '' || !str_contains($url, 'creativecommons.org')) {
            return false;
        }
        if (!config('music.allow_noncommercial') && str_contains($url, '-nc')) {
            return false;
        }
        if (!config('music.allow_noderivatives') && str_contains($url, '-nd')) {
            return false;
        }
        return true;
    }

    private function import(array $t, ?MusicGenre $genre): bool
    {
        if (empty($t['id']) || empty($t['audio']) || !$this->licenseAccepted($t['license_ccurl'] ?? null)) {
            return false;
        }

        $artist = Artist::firstOrCreate(
            ['provider' => 'jamendo', 'external_id' => (string) ($t['artist_id'] ?? '0')],
            ['name' => (string) ($t['artist_name'] ?? 'Artiste'), 'slug' => Str::slug(($t['artist_name'] ?? 'artiste') . '-' . ($t['artist_id'] ?? '0')), 'status' => 'approved']
        );

        $album = null;
        if (!empty($t['album_id'])) {
            $album = MusicAlbum::firstOrCreate(
                ['provider' => 'jamendo', 'external_id' => (string) $t['album_id']],
                ['artist_id' => $artist->id, 'title' => (string) ($t['album_name'] ?? 'Album'), 'cover_url' => $t['album_image'] ?? null, 'type' => 'album']
            );
        }

        $genreId = $genre?->id;
        if (!$genreId) {
            $tags = array_map('strtolower', (array) data_get($t, 'musicinfo.tags.genres', []));
            foreach (MusicGenre::whereNotNull('jamendo_tags')->get() as $g) {
                if (array_intersect($tags, array_map('trim', explode(',', strtolower($g->jamendo_tags))))) {
                    $genreId = $g->id;
                    break;
                }
            }
        }

        $track = MusicTrack::updateOrCreate(
            ['provider' => 'jamendo', 'external_id' => (string) $t['id']],
            [
                'artist_id' => $artist->id,
                'album_id' => $album?->id,
                'genre_id' => $genreId,
                'title' => mb_substr((string) ($t['name'] ?? 'Sans titre'), 0, 255),
                'cover_url' => $t['image'] ?? $t['album_image'] ?? null,
                'duration_seconds' => (int) ($t['duration'] ?? 0),
                'source_audio_url' => $t['audio'],
                'popularity' => (int) round(100 - min(100, (int) ($t['position'] ?? 50))),
                'released_at' => !empty($t['releasedate']) ? $t['releasedate'] : null,
            ]
        );
        // Un morceau retiré à la main (désactivé / rejeté) ne repasse jamais « publié » à la synchro
        if ($track->wasRecentlyCreated) {
            $track->forceFill(['status' => 'published', 'is_active' => true])->save();
        }

        $license = $track->licenses()->where('type', 'like', 'cc-%')->first() ?? new MusicLicense(['music_track_id' => $track->id]);
        $license->fill([
            'type' => $this->ccType((string) $t['license_ccurl']),
            'status' => $license->exists ? $license->status : 'active',
            'licensor' => $artist->name . ' via Jamendo',
            'rights_holders' => [['name' => $artist->name, 'role' => 'artiste']],
            'territories' => null,
            'allowed_uses' => ['video_sync', 'distribution'],
            'source_url' => $t['license_ccurl'],
            'reference' => 'jamendo:' . $t['id'],
            'restrictions' => 'Attribution obligatoire (titre et artiste affichés sur la vidéo).',
        ])->save();

        return true;
    }

    private function ccType(string $url): string
    {
        if (preg_match('#/licenses/([a-z-]+)/#i', $url, $m)) {
            return 'cc-' . strtolower($m[1]);
        }
        return 'cc';
    }
}
