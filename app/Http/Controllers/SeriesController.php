<?php

namespace App\Http\Controllers;

use App\Models\Series;
use App\Models\SeriesEpisode;
use Cloudinary\Cloudinary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Mini-dramas : une série = une SAISON publiée en bloc.
 * Les épisodes (2 minutes maximum chacun) s'ajoutent en brouillon ; « Publier la saison »
 * rend tous les épisodes visibles d'un seul coup.
 */
class SeriesController extends Controller
{
    private const MAX_EPISODE_SECONDS = 120;

    private function present(Series $s, bool $withEpisodes = false): array
    {
        $first = $s->relationLoaded('episodes') ? $s->episodes->first() : $s->episodes()->first();
        $data = [
            'id' => $s->id,
            'title' => $s->title,
            'description' => $s->description,
            'cover' => $s->cover_path ?: optional($first)->thumbnail_path,
            'season_number' => $s->season_number,
            'status' => $s->status,
            'published_at' => optional($s->published_at)->toIso8601String(),
            'views_count' => $s->views_count,
            'episodes_count' => $s->episodes_count ?? $s->episodes()->count(),
            'user' => $s->user ? [
                'id' => $s->user->id,
                'name' => $s->user->name,
                'profile_photo_path' => $s->user->profile_photo_path,
            ] : null,
        ];
        if ($withEpisodes) {
            $data['episodes'] = $s->episodes->map(fn ($e) => [
                'id' => $e->id,
                'number' => $e->number,
                'title' => $e->title,
                'video_path' => $e->video_path,
                'thumbnail_path' => $e->thumbnail_path,
                'duration_seconds' => $e->duration_seconds,
            ])->values();
        }

        return $data;
    }

    // Séries publiées (public)
    public function index()
    {
        $list = Series::where('status', 'published')->with('user:id,name,profile_photo_path')
            ->withCount('episodes')->orderByDesc('published_at')->limit(60)->get();

        return response()->json($list->map(fn ($s) => $this->present($s))->values());
    }

    // Mes séries (brouillons compris)
    public function mine(Request $request)
    {
        $list = Series::where('user_id', $request->user()->id)->with('user:id,name,profile_photo_path')
            ->withCount('episodes')->orderByDesc('id')->get();

        return response()->json($list->map(fn ($s) => $this->present($s))->values());
    }

    public function show(Request $request, int $id)
    {
        $s = Series::with(['user:id,name,profile_photo_path', 'episodes'])->findOrFail($id);
        $me = $request->user('sanctum');
        if ($s->status !== 'published' && (!$me || $me->id !== $s->user_id)) {
            return response()->json(['message' => 'Série introuvable.'], 404);
        }
        if ($s->status === 'published' && (!$me || $me->id !== $s->user_id)) {
            $s->increment('views_count');
        }

        return response()->json($this->present($s, true));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'season_number' => 'nullable|integer|min:1|max:50',
            'cover' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
        ]);

        $cover = null;
        if ($request->hasFile('cover')) {
            $res = (new Cloudinary())->uploadApi()->upload($request->file('cover')->getRealPath(), ['resource_type' => 'image', 'folder' => 'reem/series']);
            $cover = $res['secure_url'];
        }

        $s = Series::create([
            'user_id' => $request->user()->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'season_number' => $data['season_number'] ?? 1,
            'cover_path' => $cover,
            'status' => 'draft',
        ]);
        $s->load('user:id,name,profile_photo_path');

        return response()->json($this->present($s), 201);
    }

    public function addEpisode(Request $request, int $id)
    {
        $s = Series::where('user_id', $request->user()->id)->findOrFail($id);
        if ($s->status === 'published') {
            return response()->json(['message' => 'La saison est déjà publiée : elle ne peut plus être modifiée.'], 422);
        }
        $request->validate([
            'video' => 'required|file|mimes:mp4,mov,avi,mkv,webm|max:102400',
            'title' => 'nullable|string|max:150',
        ]);

        try {
            $cloudinary = new Cloudinary();
            $res = $cloudinary->uploadApi()->upload($request->file('video')->getRealPath(), [
                'resource_type' => 'video',
                'folder' => 'reem/series',
            ]);
            $duration = (int) ceil((float) ($res['duration'] ?? 0));
            if ($duration > self::MAX_EPISODE_SECONDS + 1) {
                try {
                    $cloudinary->uploadApi()->destroy($res['public_id'], ['resource_type' => 'video']);
                } catch (\Throwable $e) {
                }

                return response()->json(['message' => 'Un épisode dure 2 minutes maximum.'], 422);
            }

            $url = $res['secure_url'];
            $thumb = preg_replace('/\.(mp4|mov|avi|mkv|webm)$/i', '.jpg',
                str_replace('/video/upload/', '/video/upload/so_0,w_540,h_960,c_fill,q_auto/', $url));
            $number = (int) $s->episodes()->max('number') + 1;

            $ep = SeriesEpisode::create([
                'series_id' => $s->id,
                'number' => $number,
                'title' => $request->input('title') ?: 'Épisode ' . $number,
                'video_path' => $url,
                'thumbnail_path' => $thumb,
                'duration_seconds' => $duration,
            ]);

            return response()->json($ep, 201);
        } catch (\Throwable $e) {
            Log::error('Episode upload failed: ' . $e->getMessage());

            return response()->json(['message' => 'Envoi impossible : ' . $e->getMessage()], 500);
        }
    }

    public function removeEpisode(Request $request, int $id, int $episodeId)
    {
        $s = Series::where('user_id', $request->user()->id)->findOrFail($id);
        if ($s->status === 'published') {
            return response()->json(['message' => 'La saison est déjà publiée.'], 422);
        }
        $s->episodes()->where('id', $episodeId)->delete();
        // renumérote 1..n
        $n = 1;
        foreach ($s->episodes()->get() as $ep) {
            $ep->update(['number' => $n++]);
        }

        return response()->json(['ok' => true]);
    }

    // Publier la saison EN BLOC : tous les épisodes deviennent visibles d'un coup
    public function publish(Request $request, int $id)
    {
        $s = Series::where('user_id', $request->user()->id)->findOrFail($id);
        if ($s->episodes()->count() < 1) {
            return response()->json(['message' => 'Ajoute au moins un épisode avant de publier la saison.'], 422);
        }
        $s->update(['status' => 'published', 'published_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, int $id)
    {
        Series::where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }
}
