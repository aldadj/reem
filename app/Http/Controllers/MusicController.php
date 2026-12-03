<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Bibliothèque de sons de REEM (musiques libres de droits via Jamendo).
 *   GET /api/music?q=...        : populaires de la semaine, ou recherche
 *   GET /api/music/{id}/audio   : le fichier mp3 (lecture / téléchargement, avec support « Range » pour Safari)
 *
 * Il faut une clé gratuite : https://devportal.jamendo.com  puis  JAMENDO_CLIENT_ID=... dans .env
 * (ne jamais mettre cette clé dans l'application, seulement sur le serveur).
 */
class MusicController extends Controller
{
    private const API = 'https://api.jamendo.com/v3.0/tracks/';

    public function index(Request $request)
    {
        $clientId = env('JAMENDO_CLIENT_ID');
        if (!$clientId) {
            return response()->json(['message' => "La bibliothèque de sons n'est pas encore configurée sur le serveur."], 503);
        }

        $q = trim(mb_substr((string) $request->query('q', ''), 0, 60));
        $limit = max(5, min((int) $request->query('limit', 30), 50));
        $key = 'music:list:' . md5($q . '|' . $limit);

        $tracks = Cache::remember($key, 600, function () use ($clientId, $q, $limit) {
            $params = [
                'client_id' => $clientId,
                'format' => 'json',
                'limit' => $limit,
                'audioformat' => 'mp32',
                'imagesize' => 200,
                'include' => 'musicinfo',
                'order' => $q === '' ? 'popularity_week' : 'relevance',
            ];
            if ($q !== '') {
                $params['search'] = $q;
            }
            $response = Http::timeout(12)->acceptJson()->get(self::API, $params);
            if (!$response->ok()) {
                Log::warning('Jamendo : réponse ' . $response->status());
                return null;
            }
            $items = [];
            foreach (($response->json('results') ?? []) as $t) {
                if (empty($t['id']) || empty($t['audio'])) {
                    continue;
                }
                $items[] = [
                    'id' => (int) $t['id'],
                    'title' => (string) ($t['name'] ?? 'Sans titre'),
                    'artist' => (string) ($t['artist_name'] ?? ''),
                    'duration' => (int) ($t['duration'] ?? 0),
                    'cover' => (string) ($t['image'] ?? $t['album_image'] ?? ''),
                ];
            }
            return $items;
        });

        if ($tracks === null) {
            Cache::forget($key);
            return response()->json(['message' => 'Bibliothèque de sons indisponible pour le moment.'], 502);
        }

        return response()->json(['data' => $tracks], 200);
    }

    public function audio(Request $request, int $id)
    {
        $clientId = env('JAMENDO_CLIENT_ID');
        if (!$clientId) {
            return response()->json(['message' => 'Bibliothèque de sons non configurée.'], 503);
        }

        $dir = storage_path('app/music_cache');
        File::ensureDirectoryExists($dir);
        $file = $dir . '/' . $id . '.mp3';

        if (!is_file($file) || filesize($file) < 1024) {
            $meta = Http::timeout(12)->acceptJson()->get(self::API, [
                'client_id' => $clientId, 'format' => 'json', 'id' => $id, 'audioformat' => 'mp32',
            ]);
            $url = $meta->ok() ? ($meta->json('results.0.audio') ?? null) : null;
            $host = $url ? (string) parse_url($url, PHP_URL_HOST) : '';
            // On ne télécharge que depuis Jamendo
            if (!$url || !str_ends_with($host, 'jamendo.com')) {
                return response()->json(['message' => 'Son introuvable.'], 404);
            }
            $audio = Http::timeout(40)->get($url);
            if (!$audio->ok() || strlen($audio->body()) < 1024) {
                return response()->json(['message' => 'Son indisponible.'], 502);
            }
            file_put_contents($file, $audio->body());
        }

        $size = filesize($file);
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $headers = [
            'Content-Type' => 'audio/mpeg',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'public, max-age=86400',
        ];

        // Safari exige le support des requêtes « Range » pour lire un son
        $range = $request->header('Range');
        if ($range && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m)) {
            if ($m[1] === '' && $m[2] !== '') {
                $start = max(0, $size - (int) $m[2]);
            } else {
                $start = $m[1] === '' ? 0 : (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($start > $end || $start >= $size) {
                return response('', 416, ['Content-Range' => "bytes */{$size}"]);
            }
            $status = 206;
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        $length = $end - $start + 1;
        $headers['Content-Length'] = (string) $length;

        $handle = fopen($file, 'rb');
        fseek($handle, $start);
        $body = fread($handle, $length);
        fclose($handle);

        return response($body, $status, $headers);
    }
}
