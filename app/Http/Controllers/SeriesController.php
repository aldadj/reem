<?php

namespace App\Http\Controllers;

use App\Models\Series;
use App\Models\SeriesEpisode;
use App\Models\SeriesUnlock;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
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

    private function present(Series $s, bool $withEpisodes = false, $me = null): array
    {
        $price = (int) $s->price_coins;
        $owner = $me && (int) $me->id === (int) $s->user_id;
        $unlocked = $price <= 0 || $owner || ($me && SeriesUnlock::where('user_id', $me->id)->where('series_id', $s->id)->exists());
        $free = (int) $s->free_episodes;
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
            'price_coins' => $price,
            'free_episodes' => $free,
            'unlocked' => $unlocked,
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
                // épisode payant non débloqué : l'adresse de la vidéo n'est JAMAIS envoyée
                'locked' => !$unlocked && $e->number > $free,
                'video_path' => (!$unlocked && $e->number > $free) ? null : $e->video_path,
                'thumbnail_path' => $e->thumbnail_path,
                'duration_seconds' => $e->duration_seconds,
            ])->values();
        }

        return $data;
    }

    // Séries publiées (public)
    public function index(Request $request)
    {
        $list = Series::where('status', 'published')->with('user:id,name,profile_photo_path')
            ->withCount('episodes')->orderByDesc('published_at')->limit(60)->get();

        return response()->json($list->map(fn ($s) => $this->present($s, false, $request->user('sanctum')))->values());
    }

    // Mes séries (brouillons compris)
    public function mine(Request $request)
    {
        $list = Series::where('user_id', $request->user()->id)->with('user:id,name,profile_photo_path')
            ->withCount('episodes')->orderByDesc('id')->get();

        return response()->json($list->map(fn ($s) => $this->present($s, false, $request->user()))->values());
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

        return response()->json($this->present($s, true, $me));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'season_number' => 'nullable|integer|min:1|max:50',
            'cover' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
            'price_coins' => 'nullable|integer|min:0|max:20000',
            'free_episodes' => 'nullable|integer|min:0|max:30',
        ]);

        $cover = null;
        if ($request->hasFile('cover')) {
            $coverFile = $request->file('cover');
            $res = \App\Services\MediaStore::enabled()
                ? \App\Services\MediaStore::upload($coverFile->getRealPath(), 'reem/series', $coverFile->getClientOriginalExtension() ?: 'jpg')
                : (new Cloudinary())->uploadApi()->upload($coverFile->getRealPath(), ['resource_type' => 'image', 'folder' => 'reem/series']);
            $cover = $res['secure_url'];
        }

        $s = Series::create([
            'user_id' => $request->user()->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'season_number' => $data['season_number'] ?? 1,
            'cover_path' => $cover,
            'price_coins' => $data['price_coins'] ?? 0,
            'free_episodes' => $data['free_episodes'] ?? 1,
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
            $videoFile = $request->file('video');
            $useB2 = \App\Services\MediaStore::enabled();
            if ($useB2) {
                $res = \App\Services\MediaStore::upload($videoFile->getRealPath(), 'reem/series', $videoFile->getClientOriginalExtension() ?: 'mp4');
                $res['duration'] = \App\Services\MediaStore::duration($videoFile->getRealPath());
            } else {
                $cloudinary = new Cloudinary();
                $res = $cloudinary->uploadApi()->upload($videoFile->getRealPath(), [
                    'resource_type' => 'video',
                    'folder' => 'reem/series',
                ]);
            }
            $duration = (int) ceil((float) ($res['duration'] ?? 0));
            if ($duration > self::MAX_EPISODE_SECONDS + 1) {
                try {
                    if ($useB2) {
                        \App\Services\MediaStore::delete($res['public_id']);
                    } else {
                        $cloudinary->uploadApi()->destroy($res['public_id'], ['resource_type' => 'video']);
                    }
                } catch (\Throwable $e) {
                }

                return response()->json(['message' => 'Un épisode dure 2 minutes maximum.'], 422);
            }

            $url = $res['secure_url'];
            $thumb = $useB2
                ? \App\Services\MediaStore::uploadThumbnailFor($videoFile->getRealPath(), 'reem/thumbnails')
                : preg_replace('/\.(mp4|mov|avi|mkv|webm)$/i', '.jpg',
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

    // Débloquer toute la saison avec des pièces (le créateur reçoit sa part en F CFA)
    public function unlock(Request $request, int $id)
    {
        $s = Series::where('status', 'published')->findOrFail($id);
        $me = $request->user();
        $price = (int) $s->price_coins;
        if ($price <= 0 || (int) $s->user_id === (int) $me->id) {
            return response()->json(['message' => 'Cette saison est déjà accessible.'], 422);
        }

        try {
            $balance = DB::transaction(function () use ($s, $me, $price) {
                WalletService::lock($me->id);
                if (SeriesUnlock::where('user_id', $me->id)->where('series_id', $s->id)->exists()) {
                    throw new \RuntimeException('Déjà débloquée.', 422);
                }
                $w = WalletService::spendCoins($me->id, $price, 'series_unlock', 'Saison débloquée : ' . $s->title, 'series', $s->id);
                SeriesUnlock::create(['user_id' => $me->id, 'series_id' => $s->id, 'coins_paid' => $price]);
                $earn = WalletService::earningsFor($price, (float) config('payments.series_share'));
                if ($earn > 0) {
                    WalletService::addEarnings($s->user_id, $earn, 'series_sale', 'Saison achetée : ' . $s->title, 'series', $s->id);
                }

                return (int) $w->coins;
            });
        } catch (\RuntimeException $e) {
            if (in_array($e->getCode(), [402, 422], true)) {
                return response()->json(['message' => $e->getMessage(), 'need_coins' => $e->getCode() === 402], (int) $e->getCode());
            }
            throw $e;
        }

        return response()->json(['ok' => true, 'balance' => $balance]);
    }

    public function destroy(Request $request, int $id)
    {
        Series::where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }
}
