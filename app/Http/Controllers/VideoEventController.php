<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Services\FeedRanker;
use App\Services\ViewPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Collecte des événements de visionnage envoyés PAR LOTS par l'application.
 * POST /videos/events { device_id?, events: [ {uid, video_id, type: watch|share, watched_ms?, duration_ms?, replays?} ] }
 * Le serveur valide tout et décide seul de ce qui compte : l'application n'envoie jamais de score.
 */
class VideoEventController extends Controller
{
    private const MAX_EVENTS_PER_VIDEO_PER_HOUR = 30;

    public function store(Request $request)
    {
        $data = $request->validate([
            'device_id' => 'nullable|string|max:64',
            'events' => 'required|array|min:1|max:50',
            'events.*.uid' => 'required|string|max:40',
            'events.*.video_id' => 'required|integer|min:1',
            'events.*.type' => 'required|string|in:watch,share',
            'events.*.watched_ms' => 'nullable|integer|min:0|max:7200000',
            'events.*.duration_ms' => 'nullable|integer|min:0|max:7200000',
            'events.*.replays' => 'nullable|integer|min:0|max:50',
        ]);

        $viewer = $request->user('sanctum');
        $viewerId = $viewer?->id;
        $deviceKey = ($data['device_id'] ?? '') !== '' ? $data['device_id'] : (string) $request->ip();
        $deviceHash = sha1($deviceKey);
        $who = $viewerId ? 'u' . $viewerId : 'd' . $deviceHash;

        $ids = array_values(array_unique(array_map(fn ($e) => (int) $e['video_id'], $data['events'])));
        $videos = Video::select('id', 'user_id', 'description', 'visibility')->whereIn('id', $ids)->get()->keyBy('id');

        $accepted = 0;
        foreach ($data['events'] as $e) {
            $video = $videos->get((int) $e['video_id']);
            // vidéo supprimée, non publique ou à soi : l'événement est ignoré
            if (!$video || !in_array($video->visibility, [null, 'public'], true)) {
                continue;
            }
            if ($viewerId && $viewerId === (int) $video->user_id) {
                continue;
            }
            // limite anti-abus : trop d'événements pour la même vidéo en une heure
            $key = 'ev:' . $who . ':' . $video->id;
            Cache::add($key, 0, 3600);
            if (Cache::increment($key) > self::MAX_EVENTS_PER_VIDEO_PER_HOUR) {
                continue;
            }

            $type = $e['type'];
            $duration = (int) ($e['duration_ms'] ?? 0);
            $replays = (int) ($e['replays'] ?? 0);
            $watched = (int) ($e['watched_ms'] ?? 0);
            if ($type === 'watch') {
                if ($duration < 500) {
                    continue; // durée absurde
                }
                // impossible de regarder plus longtemps que (relectures + 1) fois la durée
                $watched = min($watched, ($replays + 1) * $duration + 1500);
            }

            // doublon (même uid déjà reçu, par exemple renvoi après coupure réseau) : ignoré
            $inserted = DB::table('viewer_events')->insertOrIgnore([
                'uid' => $e['uid'],
                'user_id' => $viewerId,
                'device_hash' => $viewerId ? null : $deviceHash,
                'video_id' => $video->id,
                'type' => $type,
                'watched_ms' => $type === 'watch' ? $watched : 0,
                'duration_ms' => $type === 'watch' ? $duration : 0,
                'replays' => $type === 'watch' ? $replays : 0,
                'created_at' => now(),
            ]);
            if (!$inserted) {
                continue;
            }
            $accepted++;

            if ($type === 'watch') {
                FeedRanker::recordWatch($video->id, (int) $video->user_id, $video->description, $watched, $duration, $viewerId, $replays);
                if ($watched >= ViewPolicy::MIN_WATCH_MS) {
                    ViewPolicy::count($video, $viewerId, $deviceKey);
                }
            } else {
                DB::table('video_stats')->insertOrIgnore(['video_id' => $video->id, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('video_stats')->where('video_id', $video->id)->increment('shares');
                if ($viewerId) {
                    FeedRanker::bump($viewerId, 'author', (string) $video->user_id, 1.0);
                }
            }
        }

        return response()->json(['ok' => true, 'accepted' => $accepted]);
    }
}
