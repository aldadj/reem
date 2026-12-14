<?php

namespace App\Services;

use App\Models\Video;
use App\Models\VideoView;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Règle UNIQUE de comptage des vues (utilisée par /videos/{id}/view et par /videos/events) :
 *  - le propriétaire ne gonfle pas ses vues ;
 *  - utilisateur connecté : une vue par vidéo, pour toujours (table video_views, clé unique) ;
 *  - visiteur anonyme : une vue par appareil (ou par IP à défaut) et par vidéo, par heure ;
 *  - la lecture réelle minimale (2 s) est vérifiée par l'appelant.
 */
class ViewPolicy
{
    public const MIN_WATCH_MS = 2000;

    public static function count(Video $video, ?int $viewerId, string $deviceKey): bool
    {
        if ($viewerId && $viewerId === (int) $video->user_id) {
            return false;
        }
        if ($viewerId) {
            try {
                $row = VideoView::firstOrCreate(['video_id' => $video->id, 'user_id' => $viewerId]);
            } catch (QueryException $e) {
                return false; // deux envois simultanés : l'autre a déjà compté
            }
            if (!$row->wasRecentlyCreated) {
                return false;
            }
        } elseif (!Cache::add('view:anon:' . sha1($deviceKey) . ':' . $video->id, 1, 3600)) {
            return false;
        }

        DB::table('videos')->where('id', $video->id)->increment('views_count');
        DB::table('video_stats')->insertOrIgnore(['video_id' => $video->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('video_stats')->where('video_id', $video->id)->increment('qualified_views');

        return true;
    }
}
