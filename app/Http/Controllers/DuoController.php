<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Services\MediaStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/** Duo : la vidéo d'origine à gauche, la mienne à droite. Enregistré en brouillon. */
class DuoController extends Controller
{
    public function store(Request $request, int $id)
    {
        set_time_limit(0);
        $original = Video::with('user')->findOrFail($id);
        abort_unless(in_array($original->visibility, ['public', null], true), 403, 'Cette vidéo n’accepte pas les duos.');
        $request->validate(['video' => 'required|file|max:81920']);
        abort_unless(MediaStore::enabled(), 503, 'Stockage non configuré.');

        $dir = storage_path('app/duo-' . Str::random(12));
        mkdir($dir, 0775, true);
        try {
            $mine = $request->file('video')->move($dir, 'mine')->getPathname();
            $theirs = "$dir/theirs";
            abort_unless(Http::timeout(120)->sink($theirs)->get($original->video_path)->successful(), 502, 'Vidéo d’origine illisible.');

            $side = fn (int $i, string $name) => "[$i:v]scale=360:640:force_original_aspect_ratio=increase,crop=360:640,fps=30,setsar=1[$name]";
            $graph = $side(0, 'l') . ';' . $side(1, 'r') . ';[l][r]hstack,pad=720:1280:0:320,format=yuv420p[v]';
            $audio = [];
            if ($this->hasAudio($theirs)) {
                $audio[] = '[0:a]volume=0.6[a0]';
            }
            if ($this->hasAudio($mine)) {
                $audio[] = '[1:a]volume=1.0[a1]';
            }
            if (count($audio) === 2) {
                $graph .= ';' . implode(';', $audio) . ';[a0][a1]amix=inputs=2:duration=longest[a]';
            } elseif ($audio) {
                $graph .= ';' . str_replace(['[a0]', '[a1]'], '[a]', $audio[0]);
            }

            $out = "$dir/duo.mp4";
            // La durée suit ma vidéo ; l'original tourne en boucle s'il est plus court
            $length = min(60, max(1, $this->duration($mine) ?: (int) $request->input('seconds', 30)));
            $this->ffmpeg(array_merge(
                ['-stream_loop', '-1', '-i', $theirs, '-i', $mine, '-filter_complex', $graph, '-map', '[v]'],
                $audio ? ['-map', '[a]', '-c:a', 'aac', '-b:a', '128k'] : [],
                ['-t', (string) $length, '-threads', '1', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '27', '-movflags', '+faststart', $out]
            ));
            $this->ffmpeg(['-i', $out, '-frames:v', '1', '-q:v', '4', "$dir/thumb.jpg"]);

            $user = $request->user();
            $video = MediaStore::upload($out, 'reem/videos', 'mp4');
            $thumb = MediaStore::upload("$dir/thumb.jpg", 'reem/thumbnails', 'jpg');
            $text = 'Duo avec ' . ($original->user->name ?? 'un membre') . ' #Duo';
            $duo = Video::create([
                'user_id' => $user->id,
                'title' => $text,
                'description' => $text,
                'video_path' => $video['secure_url'],
                'thumbnail_path' => $thumb['secure_url'],
                'visibility' => 'private',
                'is_draft' => true,
            ]);

            return response()->json(['message' => 'Duo enregistré dans tes brouillons', 'id' => $duo->id], 201);
        } finally {
            foreach (glob("$dir/*") as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function ffmpeg(array $args): void
    {
        $result = Process::timeout(900)->run(array_merge([env('FFMPEG_PATH', 'ffmpeg'), '-nostdin', '-y'], $args));
        if (!$result->successful()) {
            throw new \RuntimeException('Duo : ' . substr($result->errorOutput(), -600));
        }
    }

    private function probe(array $args, string $file): string
    {
        return trim(Process::timeout(60)->run(array_merge(
            [env('FFPROBE_PATH', 'ffprobe'), '-v', 'error'], $args, ['-of', 'csv=p=0', $file]
        ))->output());
    }

    private function hasAudio(string $file): bool
    {
        return $this->probe(['-select_streams', 'a', '-show_entries', 'stream=index'], $file) !== '';
    }

    private function duration(string $file): int
    {
        // Les enregistrements du navigateur n'indiquent pas toujours leur durée
        return (int) ceil((float) $this->probe(['-show_entries', 'format=duration'], $file));
    }
}
