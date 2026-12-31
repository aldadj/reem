<?php

namespace App\Http\Controllers;

use App\Services\VideoComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Montage vidéo pour le web (le navigateur ne peut pas lancer ffmpeg).
 * POST /api/compose  (connecté)
 *   clips[]  : les fichiers (vidéos ou photos), dans l'ordre de la ligne de montage
 *   spec     : JSON {"clips":[{"start_ms":0,"end_ms":3000}, ...], "mute":false,
 *              "original_volume":1,"music_volume":1,"crop_fill":false,"zoom":1,"pan_x":0,"pan_y":0,
 *              "filter":{"sat":1,"contrast":1,"brightness":0,"r":1,"g":1,"b":1,"fade":0,
 *                        "sepia":false,"vignette":false,"grain":0}}
 *   music    : (option) fichier audio
 * Réponse : le fichier mp4 monté.
 */
class ComposeController extends Controller
{
    private const MAX_CLIPS = 12;
    private const MAX_TOTAL_MS = 5 * 60 * 1000;

    public function compose(Request $request, VideoComposer $composer)
    {
        @set_time_limit(600);

        $files = $request->file('clips', []);
        if (!is_array($files)) {
            $files = [$files];
        }
        $spec = json_decode((string) $request->input('spec', ''), true);

        if (!$files || !is_array($spec) || !isset($spec['clips']) || !is_array($spec['clips'])) {
            return response()->json(['message' => 'Requête de montage invalide.'], 422);
        }
        if (count($files) > self::MAX_CLIPS || count($files) !== count($spec['clips'])) {
            return response()->json(['message' => 'Nombre de clips invalide (12 maximum).'], 422);
        }

        if (!$composer->isAvailable()) {
            Log::error('Montage impossible : ffmpeg introuvable (vérifie FFMPEG_PATH dans .env).');
            return response()->json(['message' => "Le montage n'est pas disponible sur le serveur pour le moment."], 503);
        }

        $dir = storage_path('app/compose/' . Str::uuid());
        File::ensureDirectoryExists($dir);
        $output = $dir . '/out.mp4';

        try {
            $clips = [];
            $totalMs = 0;
            foreach (array_values($files) as $i => $file) {
                if (!$file || !$file->isValid()) {
                    return response()->json(['message' => "Fichier n°" . ($i + 1) . ' invalide.'], 422);
                }
                $mime = (string) $file->getMimeType();
                $isImage = str_starts_with($mime, 'image/');
                if (!$isImage && !str_starts_with($mime, 'video/')) {
                    return response()->json(['message' => "Format non pris en charge (fichier n°" . ($i + 1) . ').'], 422);
                }

                $item = $spec['clips'][$i] ?? [];
                $start = max(0.0, (float) ($item['start_ms'] ?? 0));
                $end = (float) ($item['end_ms'] ?? 0);
                if ($isImage) {
                    $start = 0.0;
                    $end = max(500.0, min(10000.0, $end ?: 3000.0));
                }
                if ($end - $start < 300) {
                    return response()->json(['message' => "Durée invalide (clip n°" . ($i + 1) . ').'], 422);
                }
                $speed = $isImage ? 1.0 : max(0.3, min(3.0, (float) ($item['speed'] ?? 1)));
                $totalMs += ($end - $start) / $speed;

                // Nom choisi par le serveur : jamais celui du client
                $path = $dir . '/in_' . $i . '.bin';
                $file->move($dir, 'in_' . $i . '.bin');
                $clips[] = ['path' => $path, 'is_image' => $isImage, 'start_ms' => $start, 'end_ms' => $end, 'speed' => $speed];
            }
            if ($totalMs > self::MAX_TOTAL_MS) {
                return response()->json(['message' => 'La vidéo finale dépasse 5 minutes.'], 422);
            }

            $musicPath = null;
            $music = $request->file('music');
            if ($music && $music->isValid()) {
                $musicMime = (string) $music->getMimeType();
                if (!str_starts_with($musicMime, 'audio/') && !str_starts_with($musicMime, 'video/')) {
                    return response()->json(['message' => 'Fichier audio ou vidéo non pris en charge.'], 422);
                }
                if (!$composer->sourceHasAudio($music->getRealPath())) {
                    return response()->json(['message' => 'Cette source ne contient pas de piste audio.'], 422);
                }
                $music->move($dir, 'music.bin');
                $musicPath = $dir . '/music.bin';
            }

            $composer->compose($clips, [
                'mute' => !empty($spec['mute']),
                'voice' => is_string($spec['voice'] ?? null) ? $spec['voice'] : '',
                'original_volume' => $spec['original_volume'] ?? 1,
                'music_volume' => $spec['music_volume'] ?? 1,
                'music_start_ms' => $spec['music_start_ms'] ?? 0,
                'crop_fill' => !empty($spec['crop_fill']),
                'zoom' => $spec['zoom'] ?? 1,
                'pan_x' => $spec['pan_x'] ?? 0,
                'pan_y' => $spec['pan_y'] ?? 0,
                'filter' => is_array($spec['filter'] ?? null) ? $spec['filter'] : [],
                'look' => is_array($spec['look'] ?? null) ? $spec['look'] : [],
            ], $musicPath, $output);

            // Textes et stickers : image transparente incrustée dans la vidéo
            if ($request->hasFile('overlay')) {
                $request->file('overlay')->move($dir, 'overlay.png');
                $final = $dir . '/final.mp4';
                $done = \Illuminate\Support\Facades\Process::timeout(900)->run([
                    env('FFMPEG_PATH', 'ffmpeg'), '-nostdin', '-y', '-i', $output, '-i', $dir . '/overlay.png',
                    '-filter_complex', '[1:v]scale=720:1280[o];[0:v][o]overlay=0:0',
                    '-threads', '1', '-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p', '-c:a', 'copy', $final,
                ]);
                if (!$done->successful()) {
                    throw new \RuntimeException('Incrustation : ' . $done->errorOutput());
                }
                $output = $final;
            }

            // On lit le résultat puis on nettoie tout le dossier
            $bytes = file_get_contents($output);

            return response($bytes, 200, [
                'Content-Type' => 'video/mp4',
                'Content-Length' => (string) strlen($bytes),
                'Cache-Control' => 'no-store',
            ]);
        } catch (\Throwable $e) {
            Log::error('Montage vidéo échoué : ' . $e->getMessage());
            return response()->json(['message' => 'Le montage a échoué. Essaie avec des clips plus courts.'], 500);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
