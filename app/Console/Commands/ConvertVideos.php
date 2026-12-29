<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\MediaStore;
use Illuminate\Console\Command;

/** Convertit en H.264 les anciennes vidéos (ex. HEVC d'iPhone : son sans image). */
class ConvertVideos extends Command
{
    protected $signature = 'videos:convert {--id= : une seule vidéo}';
    protected $description = 'Convertit en H.264 les vidéos illisibles par certains navigateurs';

    public function handle(): int
    {
        if (!MediaStore::enabled()) {
            $this->error('Stockage B2 non configuré : vérifie les variables B2_* du .env.');

            return self::FAILURE;
        }
        $base = rtrim(MediaStore::publicUrl(''), '/') . '/';
        $query = Video::query()->when($this->option('id'), fn ($q, $id) => $q->where('id', $id));

        foreach ($query->lazyById() as $video) {
            $url = (string) $video->video_path;
            if (!str_starts_with($url, $base)) {
                continue;
            }
            $done = MediaStore::normalizeToH264(substr($url, strlen($base)));
            $this->line("Vidéo {$video->id} : " . ($done ? 'convertie' : 'inchangée (voir le journal si elle reste noire)'));
        }

        return self::SUCCESS;
    }
}
