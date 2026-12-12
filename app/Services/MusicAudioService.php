<?php

namespace App\Services;

use App\Models\MusicTrack;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Process\Process;

/**
 * Accès au fichier audio d'un morceau : téléchargement UNE fois depuis la source autorisée (jamais
 * depuis une plateforme de streaming), mise en cache sur disque, liens signés qui expirent, forme d'onde.
 */
class MusicAudioService
{
    private const JAMENDO_API = 'https://api.jamendo.com/v3.0/tracks/';
    private const MAX_BYTES = 40 * 1024 * 1024;

    /** Lien signé (valable quelques minutes) vers le flux audio : à redemander quand il expire. */
    public function signedUrl(MusicTrack $track): array
    {
        $minutes = (int) config('music.signed_url_minutes', 20);
        $expires = now()->addMinutes($minutes);
        // Lien signé « relatif » (la signature ne dépend ni du http/https ni du nom de domaine, qui varient
        // derrière le proxy de Render), puis on le complète avec l'adresse publique en https.
        $path = URL::temporarySignedRoute('music.audio', $expires, ['id' => $track->id], false);
        $root = rtrim((string) config('app.url'), '/');
        if ($root === '' || str_contains($root, 'localhost') || str_contains($root, '127.0.0.1')) {
            $root = request()->getSchemeAndHttpHost();
        }
        if (!str_contains($root, 'localhost') && !str_contains($root, '127.0.0.1')) {
            $root = preg_replace('#^http://#i', 'https://', $root);
        }
        return [$root . $path, $expires];
    }

    public function filePath(MusicTrack $track): string
    {
        $dir = storage_path('app/music_cache');
        File::ensureDirectoryExists($dir);
        $name = preg_replace('/[^a-z0-9_-]/i', '', ($track->provider ?: 'reem') . '_' . ($track->external_id ?: $track->id));
        return $dir . '/' . $name . '.mp3';
    }

    /** Chemin local du fichier audio (le télécharge si besoin). null = indisponible. */
    public function ensureLocal(MusicTrack $track): ?string
    {
        $file = $this->filePath($track);
        if (is_file($file) && filesize($file) > 1024) {
            return $file;
        }

        $url = $this->resolveSourceUrl($track);
        if (!$url || !$this->hostAllowed($url)) {
            Log::warning("Musique {$track->id} : source audio absente ou hôte non autorisé.");
            return null;
        }

        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.part';
        try {
            $response = Http::timeout(60)->withOptions(['sink' => $tmp])->get($url);
            if (!$response->ok() || !is_file($tmp) || filesize($tmp) < 1024 || filesize($tmp) > self::MAX_BYTES) {
                @unlink($tmp);
                return null;
            }
            rename($tmp, $file);
            return $file;
        } catch (\Throwable $e) {
            @unlink($tmp);
            Log::warning("Musique {$track->id} : téléchargement impossible : " . $e->getMessage());
            return null;
        }
    }

    private function resolveSourceUrl(MusicTrack $track): ?string
    {
        // Les liens Jamendo peuvent expirer : on redemande un lien frais à chaque téléchargement
        if ($track->provider === 'jamendo' && $track->external_id && config('music.jamendo_client_id')) {
            try {
                $r = Http::timeout(12)->acceptJson()->get(self::JAMENDO_API, [
                    'client_id' => config('music.jamendo_client_id'),
                    'format' => 'json',
                    'id' => $track->external_id,
                    'audioformat' => 'mp32',
                ]);
                $url = $r->ok() ? $r->json('results.0.audio') : null;
                if ($url) {
                    return $url;
                }
            } catch (\Throwable $e) {
                // on retombe sur l'adresse enregistrée
            }
        }
        return $track->source_audio_url;
    }

    private function hostAllowed(string $url): bool
    {
        if (!str_starts_with($url, 'https://')) {
            return false;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        foreach ((array) config('music.allowed_audio_hosts', []) as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }
        return false;
    }

    /** Forme d'onde (120 valeurs de 0 à 1), calculée une seule fois par le serveur avec ffmpeg. */
    public function waveform(MusicTrack $track, int $bars = 120): ?array
    {
        if (is_array($track->waveform) && count($track->waveform) > 0) {
            return $track->waveform;
        }
        $file = $this->ensureLocal($track);
        if (!$file) {
            return null;
        }
        try {
            $process = new Process([
                env('FFMPEG_PATH', 'ffmpeg'), '-v', 'error', '-i', $file,
                '-ac', '1', '-ar', '4000', '-f', 's16le', '-',
            ]);
            $process->setTimeout(60);
            $process->run();
            if (!$process->isSuccessful()) {
                return null;
            }
            $samples = array_values(unpack('s*', $process->getOutput()) ?: []);
            $count = count($samples);
            if ($count < $bars) {
                return null;
            }
            $size = intdiv($count, $bars);
            $peaks = [];
            for ($i = 0; $i < $bars; $i++) {
                $max = 0;
                $end = ($i + 1) * $size;
                for ($j = $i * $size; $j < $end; $j += 4) {
                    $v = abs($samples[$j]);
                    if ($v > $max) {
                        $max = $v;
                    }
                }
                $peaks[] = round($max / 32768, 2);
            }
            $top = max($peaks) ?: 1;
            $peaks = array_map(fn ($p) => round($p / $top, 2), $peaks);
            $track->forceFill(['waveform' => $peaks])->save();
            return $peaks;
        } catch (\Throwable $e) {
            Log::warning("Forme d'onde impossible pour {$track->id} : " . $e->getMessage());
            return null;
        }
    }
}
