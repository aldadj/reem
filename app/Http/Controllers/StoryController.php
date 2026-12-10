<?php

namespace App\Http\Controllers;

use App\Models\Story;
use App\Models\StoryView;
use Cloudinary\Cloudinary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class StoryController extends Controller
{
    // Stories actives de moi et des comptes que je suis, regroupées par personne
    public function index(Request $request)
    {
        $user = $request->user();
        $followingIds = $user->following()->pluck('users.id')->all();
        $authorIds = array_merge([$user->id], $followingIds);
        // Amis = je les suis ET ils me suivent
        $friendIds = array_intersect($followingIds, $user->followers()->pluck('users.id')->all());

        $stories = Story::with('user:id,name,username,profile_photo_path')
            ->whereIn('user_id', $authorIds)
            ->active()
            ->orderBy('created_at')
            ->get();

        $viewed = StoryView::where('viewer_id', $user->id)
            ->whereIn('story_id', $stories->pluck('id'))
            ->pluck('story_id')
            ->all();

        $groups = $stories->groupBy('user_id')->map(function ($items) use ($viewed, $user, $friendIds) {
            $stories = $items->map(fn ($story) => [
                'id' => $story->id,
                'media_type' => $story->media_type,
                'media_url' => $story->media_url,
                'thumbnail_url' => $story->thumbnail_url,
                'caption' => $story->caption,
                'created_at' => $story->created_at,
                'expires_at' => $story->expires_at,
                'viewed' => in_array($story->id, $viewed),
                'views_count' => $story->user_id === $user->id ? $story->views()->count() : null,
            ])->values();

            return [
                'user' => $items->first()->user,
                'is_me' => $items->first()->user_id === $user->id,
                'is_friend' => in_array($items->first()->user_id, $friendIds),
                'has_unseen' => $stories->contains(fn ($story) => !$story['viewed']),
                'latest_at' => $items->max('created_at'),
                'stories' => $stories,
            ];
        })->values();

        // Moi d'abord, puis les stories non vues, puis les plus récentes
        $sorted = $groups->sortBy([
            ['is_me', 'desc'],
            ['has_unseen', 'desc'],
            ['latest_at', 'desc'],
        ])->values();

        return response()->json($sorted, 200);
    }

    // Qui a une story active (visible partout dans l'app) : {user_id, has_unseen}
    public function active(Request $request)
    {
        $me = $request->user()->id;

        $rows = Story::active()
            ->select('id', 'user_id')
            ->orderByDesc('id')
            ->limit(2000)
            ->get();

        $viewed = StoryView::where('viewer_id', $me)
            ->whereIn('story_id', $rows->pluck('id'))
            ->pluck('story_id')
            ->all();

        $result = $rows->groupBy('user_id')->map(function ($items, $userId) use ($viewed, $me) {
            $unseen = (int) $userId !== $me
                && $items->contains(fn ($story) => !in_array($story->id, $viewed));

            return ['user_id' => (int) $userId, 'has_unseen' => $unseen];
        })->values();

        return response()->json($result, 200);
    }

    // Les stories actives d'une personne
    public function forUser(Request $request, int $userId)
    {
        $me = $request->user()->id;

        $stories = Story::with('user:id,name,username,profile_photo_path')
            ->where('user_id', $userId)
            ->active()
            ->orderBy('created_at')
            ->get();

        if ($stories->isEmpty()) {
            return response()->json(null, 200);
        }

        $viewed = StoryView::where('viewer_id', $me)
            ->whereIn('story_id', $stories->pluck('id'))
            ->pluck('story_id')
            ->all();

        $items = $stories->map(fn ($story) => [
            'id' => $story->id,
            'media_type' => $story->media_type,
            'media_url' => $story->media_url,
            'thumbnail_url' => $story->thumbnail_url,
            'caption' => $story->caption,
            'created_at' => $story->created_at,
            'expires_at' => $story->expires_at,
            'viewed' => in_array($story->id, $viewed),
            'views_count' => $userId === $me ? $story->views()->count() : null,
        ])->values();

        return response()->json([
            'user' => $stories->first()->user,
            'is_me' => $userId === $me,
            'has_unseen' => $items->contains(fn ($story) => !$story['viewed']),
            'latest_at' => $stories->max('created_at'),
            'stories' => $items,
        ], 200);
    }

    // Publier une story (photo ou vidéo), visible pendant 24 h
    public function store(Request $request)
    {
        $request->validate([
            'media' => 'required|file|mimes:jpg,jpeg,png,webp,heic,heif,mp4,mov,webm|max:51200',
            'caption' => 'nullable|string|max:200',
        ]);

        $file = $request->file('media');
        $extension = strtolower($file->getClientOriginalExtension());
        $isVideo = str_starts_with((string) $file->getMimeType(), 'video/')
            || in_array($extension, ['mp4', 'mov', 'webm'], true);

        try {
            $upload = (new Cloudinary())->uploadApi()->upload($file->getRealPath(), [
                'resource_type' => $isVideo ? 'video' : 'image',
                'folder' => 'reem/stories',
            ]);
        } catch (\Throwable $e) {
            Log::error('Échec envoi story', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Impossible d\'envoyer la story pour le moment.'], 500);
        }

        $url = $upload['secure_url'];
        $thumbnail = null;
        if ($isVideo) {
            $thumbnail = preg_replace(
                '/\.(mp4|mov|webm)$/i',
                '.jpg',
                str_replace('/video/upload/', '/video/upload/so_0,w_480,h_800,c_fill,q_auto/', $url)
            );
        }

        $story = Story::create([
            'user_id' => $request->user()->id,
            'media_type' => $isVideo ? 'video' : 'image',
            'media_url' => $url,
            'media_public_id' => $upload['public_id'] ?? null,
            'thumbnail_url' => $thumbnail,
            'caption' => $request->input('caption'),
            'expires_at' => now()->addHours(24),
        ]);

        return response()->json($story, 201);
    }

    // Supprimer sa story avant les 24 h
    public function destroy(Request $request, int $id)
    {
        $story = Story::where('id', $id)->where('user_id', $request->user()->id)->firstOrFail();

        self::forgetMedia($story);
        $story->delete();

        return response()->json(['message' => 'Story supprimée'], 200);
    }

    // Enregistre qu'on a vu la story (une seule fois par personne)
    public function view(Request $request, int $id)
    {
        $story = Story::active()->findOrFail($id);

        if ($story->user_id !== $request->user()->id) {
            StoryView::firstOrCreate(['story_id' => $story->id, 'viewer_id' => $request->user()->id]);
        }

        return response()->json(['message' => 'ok'], 200);
    }

    // Qui a vu ma story
    public function viewers(Request $request, int $id)
    {
        $story = Story::where('id', $id)->where('user_id', $request->user()->id)->firstOrFail();

        $viewers = StoryView::with('viewer:id,name,username,profile_photo_path')
            ->where('story_id', $story->id)
            ->latest()
            ->get()
            ->map(fn ($view) => [
                'user' => $view->viewer,
                'viewed_at' => $view->created_at,
            ]);

        return response()->json($viewers, 200);
    }

    // Supprime le fichier chez Cloudinary (sans bloquer si ça échoue)
    public static function forgetMedia(Story $story): void
    {
        if (!$story->media_public_id) {
            return;
        }

        try {
            (new Cloudinary())->uploadApi()->destroy($story->media_public_id, [
                'resource_type' => $story->media_type === 'video' ? 'video' : 'image',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Suppression du fichier de story impossible', ['error' => $e->getMessage()]);
        }
    }
}
