<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AnnotatesVideos;
use App\Models\Video;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Hashtags, tendances et sous-titres.
 */
class DiscoverController extends Controller
{
    use AnnotatesVideos;

    private function publicVideos(Request $request)
    {
        $viewer = $request->user('sanctum');
        $query = Video::withCount(['likes', 'comments'])
            ->where(function ($v) {
                $v->whereNull('visibility')->orWhere('visibility', 'public');
            })
            ->with('user:id,name,username,profile_photo_path,is_verified');

        if ($viewer) {
            $query->withExists(['likes as liked_by_user' => fn ($q) => $q->where('user_id', $viewer->id)]);
            $query->withExists(['favorites as favorited_by_user' => fn ($q) => $q->where('user_id', $viewer->id)]);
        }
        return [$query, $viewer];
    }

    /** GET /hashtags/{tag}/videos */
    public function hashtagVideos(Request $request, string $tag)
    {
        $tag = ltrim(trim($tag), '#');
        if ($tag === '' || mb_strlen($tag) > 60) {
            return response()->json(['tag' => $tag, 'videos_count' => 0, 'views_count' => 0, 'videos' => []], 200);
        }
        $like = '%#' . addcslashes($tag, '%_\\') . '%';

        [$query, $viewer] = $this->publicVideos($request);
        $query->where(function ($q) use ($like) {
            $q->where('title', 'like', $like)->orWhere('description', 'like', $like);
        })->orderByDesc('views_count')->orderByDesc('created_at');

        // Le LIKE peut aussi trouver #tagada pour #tag : on garde seulement le mot exact
        $pattern = '/#' . preg_quote($tag, '/') . '(?![\p{L}\p{N}_])/iu';
        $videos = $query->limit(120)->get()->filter(
            fn ($v) => preg_match($pattern, ($v->title ?? '') . ' ' . ($v->description ?? '')) === 1
        )->values();

        $this->annotateFollowState($videos, $viewer);

        return response()->json([
            'tag' => $tag,
            'videos_count' => $videos->count(),
            'views_count' => (int) $videos->sum('views_count'),
            'videos' => $videos,
        ], 200);
    }

    /** GET /trending/hashtags : les hashtags les plus utilisés ces 14 derniers jours */
    public function trendingHashtags()
    {
        $data = Cache::remember('trending:hashtags', 300, function () {
            $rows = Video::where('created_at', '>=', now()->subDays(14))
                ->where(function ($v) {
                    $v->whereNull('visibility')->orWhere('visibility', 'public');
                })
                ->orderByDesc('created_at')
                ->limit(600)
                ->get(['id', 'title', 'description', 'views_count']);

            $stats = [];
            foreach ($rows as $row) {
                preg_match_all('/#([\p{L}\p{N}_]{2,40})/u', ($row->title ?? '') . ' ' . ($row->description ?? ''), $m);
                foreach (array_unique(array_map('mb_strtolower', $m[1])) as $tag) {
                    $stats[$tag]['tag'] = $tag;
                    $stats[$tag]['videos_count'] = ($stats[$tag]['videos_count'] ?? 0) + 1;
                    $stats[$tag]['views_count'] = ($stats[$tag]['views_count'] ?? 0) + (int) $row->views_count;
                }
            }
            usort($stats, fn ($a, $b) => [$b['videos_count'], $b['views_count']] <=> [$a['videos_count'], $a['views_count']]);
            return array_slice(array_values($stats), 0, 20);
        });

        return response()->json($data, 200);
    }

    /** GET /trending/videos : classement des vidéos les plus populaires de la semaine */
    public function trendingVideos(Request $request)
    {
        [$query, $viewer] = $this->publicVideos($request);
        $videos = $query->where('created_at', '>=', now()->subDays(14))
            ->orderByRaw('(views_count + (SELECT COUNT(*) FROM likes WHERE likes.video_id = videos.id) * 5) DESC')
            ->limit(30)
            ->get();

        // Si la semaine est calme, on complète avec les plus vues de tous les temps
        if ($videos->count() < 10) {
            [$q2] = $this->publicVideos($request);
            $videos = $q2->orderByDesc('views_count')->limit(30)->get();
        }
        $this->annotateFollowState($videos, $viewer);

        return response()->json($videos, 200);
    }

    /**
     * GET /videos/{id}/subtitles
     * Sous-titres générés une seule fois (Whisper d'OpenAI) puis gardés en base.
     * Demande la variable OPENAI_API_KEY sur Render ; sinon renvoie status "unavailable".
     */
    public function subtitles(Request $request, int $id)
    {
        $video = Video::find($id);
        if (!$video || !in_array($video->visibility, [null, 'public'], true)) {
            return response()->json(['message' => 'Vidéo introuvable'], 404);
        }
        if (is_array($video->subtitles)) {
            return response()->json(['status' => 'ready', 'cues' => $video->subtitles], 200);
        }

        $key = env('OPENAI_API_KEY');
        if (!$key) {
            return response()->json(['status' => 'unavailable', 'cues' => []], 200);
        }
        if (!Cache::add('subtitles:lock:' . $video->id, 1, 120)) {
            return response()->json(['status' => 'pending', 'cues' => []], 200);
        }

        try {
            @set_time_limit(150);
            $url = (string) $video->video_path;
            if ($url === '' || !str_starts_with($url, 'http')) {
                return response()->json(['status' => 'unavailable', 'cues' => []], 200);
            }
            $file = Http::timeout(60)->get($url);
            if (!$file->ok() || strlen($file->body()) > 24 * 1024 * 1024) {
                return response()->json(['status' => 'unavailable', 'cues' => []], 200);
            }

            $res = Http::withToken($key)->timeout(120)
                ->attach('file', $file->body(), 'video.mp4')
                ->post('https://api.openai.com/v1/audio/transcriptions', [
                    'model' => 'whisper-1',
                    'response_format' => 'verbose_json',
                ]);
            if (!$res->ok()) {
                return response()->json(['status' => 'unavailable', 'cues' => []], 200);
            }

            $cues = [];
            foreach (($res->json('segments') ?? []) as $seg) {
                $text = trim((string) ($seg['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $cues[] = [
                    'start' => round((float) ($seg['start'] ?? 0), 2),
                    'end' => round((float) ($seg['end'] ?? 0), 2),
                    'text' => $text,
                ];
            }
            $video->subtitles = $cues;
            $video->save();

            return response()->json(['status' => 'ready', 'cues' => $cues], 200);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['status' => 'unavailable', 'cues' => []], 200);
        } finally {
            Cache::forget('subtitles:lock:' . $video->id);
        }
    }
}
