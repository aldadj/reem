<?php

namespace App\Services;

use App\Models\Artist;
use App\Models\MusicAlbum;
use App\Models\MusicGenre;
use App\Models\MusicLicense;
use App\Models\MusicTrack;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Catalogue Jamendo (musique Creative Commons) : recherche en direct et import dans REEM MUSIC.
 * Chaque morceau importé reçoit sa licence enregistrée ; les licences NC / ND sont refusées (config/music.php).
 */
class JamendoCatalog
{
    private const API = 'https://api.jamendo.com/v3.0/tracks/';

    public function licenseAccepted(?string $url): bool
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

    /** Cherche chez Jamendo et importe les morceaux utilisables. Retourne le nombre de morceaux importés. */
    public function searchAndImport(string $query, int $limit = 30): int
    {
        $clientId = config('music.jamendo_client_id');
        if (!$clientId) {
            return 0;
        }
        try {
            $r = Http::timeout(15)->acceptJson()->get(self::API, [
                'client_id' => $clientId, 'format' => 'json', 'limit' => max(5, min($limit, 50)),
                'audioformat' => 'mp32', 'imagesize' => 300, 'audiodlallowed' => 'true',
                'include' => 'musicinfo', 'search' => $query, 'order' => 'relevance',
            ]);
            if (!$r->ok()) {
                Log::warning('Jamendo recherche : réponse ' . $r->status());
                return 0;
            }
            $count = 0;
            foreach ($r->json('results') ?? [] as $t) {
                if ($this->import($t, null)) {
                    $count++;
                }
            }
            return $count;
        } catch (\Throwable $e) {
            Log::warning('Jamendo recherche impossible : ' . $e->getMessage());
            return 0;
        }
    }

    public function import(array $t, ?MusicGenre $genre): bool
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

        $license = $track->licenses()->where('type', 'like', 'cc%')->first() ?? new MusicLicense(['music_track_id' => $track->id]);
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
