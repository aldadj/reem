<?php

namespace App\Http\Controllers;

use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryLike;
use App\Models\StoryView;
use App\Models\UserNotification;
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

        $social = self::social($stories->pluck('id')->all(), $user->id);

        $groups = $stories->groupBy('user_id')->map(function ($items) use ($viewed, $user, $friendIds, $social) {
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
                'likes_count' => $social[$story->id]['likes_count'] ?? 0,
                'liked' => $social[$story->id]['liked'] ?? false,
                'comments_count' => $social[$story->id]['comments_count'] ?? 0,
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

        $social = self::social($stories->pluck('id')->all(), $me);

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
            'likes_count' => $social[$story->id]['likes_count'] ?? 0,
            'liked' => $social[$story->id]['liked'] ?? false,
            'comments_count' => $social[$story->id]['comments_count'] ?? 0,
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
            $useB2 = \App\Services\MediaStore::enabled();
            $upload = $useB2
                ? \App\Services\MediaStore::upload($file->getRealPath(), 'reem/stories', $extension ?: ($isVideo ? 'mp4' : 'jpg'))
                : (new Cloudinary())->uploadApi()->upload($file->getRealPath(), [
                    'resource_type' => $isVideo ? 'video' : 'image',
                    'folder' => 'reem/stories',
                ]);
        } catch (\Throwable $e) {
            Log::error('Échec envoi story', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Impossible d\'envoyer la story pour le moment.'], 500);
        }

        $url = $upload['secure_url'];
        $thumbnail = null;
        if ($isVideo && $useB2) {
            $thumbnail = \App\Services\MediaStore::uploadThumbnailFor($file->getRealPath(), 'reem/thumbnails');
        } elseif ($isVideo) {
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

    // J'aime / commentaires de plusieurs stories d'un coup : [story_id => [likes_count, liked, comments_count]]
    private static function social(array $storyIds, int $me): array
    {
        if (empty($storyIds)) {
            return [];
        }
        $likes = StoryLike::whereIn('story_id', $storyIds)->selectRaw('story_id, count(*) as c')->groupBy('story_id')->pluck('c', 'story_id');
        $mine = StoryLike::whereIn('story_id', $storyIds)->where('user_id', $me)->pluck('story_id')->all();
        $comments = StoryComment::whereIn('story_id', $storyIds)->selectRaw('story_id, count(*) as c')->groupBy('story_id')->pluck('c', 'story_id');
        $out = [];
        foreach ($storyIds as $id) {
            $out[$id] = [
                'likes_count' => (int) ($likes[$id] ?? 0),
                'liked' => in_array($id, $mine),
                'comments_count' => (int) ($comments[$id] ?? 0),
            ];
        }
        return $out;
    }

    // Aimer / ne plus aimer une story
    public function like(Request $request, int $id)
    {
        $story = Story::active()->findOrFail($id);
        $user = $request->user();

        $existing = StoryLike::where('story_id', $story->id)->where('user_id', $user->id)->first();
        if ($existing) {
            $existing->delete();
            $liked = false;
        } else {
            StoryLike::firstOrCreate(['story_id' => $story->id, 'user_id' => $user->id]);
            $liked = true;
            if ($story->user_id !== $user->id) {
                UserNotification::create([
                    'user_id' => $story->user_id,
                    'actor_id' => $user->id,
                    'type' => 'story_like',
                    'subject_type' => 'story',
                    'subject_id' => $story->id,
                    'message' => "{$user->name} a aimé votre story.",
                    'data' => json_encode(['story_id' => $story->id]),
                ]);
            }
        }

        return response()->json([
            'liked' => $liked,
            'likes_count' => StoryLike::where('story_id', $story->id)->count(),
        ], 200);
    }

    // Commentaires d'une story (visibles par ceux qui peuvent la voir)
    public function comments(Request $request, int $id)
    {
        $story = Story::active()->findOrFail($id);
        $me = $request->user()->id;

        $rows = StoryComment::with('user:id,name,username,profile_photo_path')
            ->where('story_id', $story->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values()
            ->map(fn ($c) => [
                'id' => $c->id,
                'body' => $c->body,
                'created_at' => $c->created_at,
                'user' => $c->user,
                'can_delete' => $c->user_id === $me || $story->user_id === $me,
            ]);

        return response()->json($rows, 200);
    }

    public function addComment(Request $request, int $id)
    {
        $data = $request->validate(['body' => 'required|string|max:300']);
        $body = trim($data['body']);
        if ($body === '') {
            return response()->json(['message' => 'Commentaire vide.'], 422);
        }

        $story = Story::active()->findOrFail($id);
        $user = $request->user();

        $blocked = \App\Services\CommentModerator::check($body, $user->id, 'story');
        if ($blocked) {
            return response()->json(['message' => $blocked], 422);
        }

        $comment = StoryComment::create(['story_id' => $story->id, 'user_id' => $user->id, 'body' => $body]);

        if ($story->user_id !== $user->id) {
            UserNotification::create([
                'user_id' => $story->user_id,
                'actor_id' => $user->id,
                'type' => 'story_comment',
                'subject_type' => 'story',
                'subject_id' => $story->id,
                'message' => "{$user->name} a commenté votre story : " . mb_substr($body, 0, 80),
                'data' => json_encode(['story_id' => $story->id, 'comment_id' => $comment->id]),
            ]);
        }

        return response()->json([
            'id' => $comment->id,
            'body' => $comment->body,
            'created_at' => $comment->created_at,
            'user' => $user->only(['id', 'name', 'username', 'profile_photo_path']),
            'can_delete' => true,
            'comments_count' => StoryComment::where('story_id', $story->id)->count(),
        ], 201);
    }

    public function deleteComment(Request $request, int $id, int $commentId)
    {
        $story = Story::findOrFail($id);
        $comment = StoryComment::where('story_id', $story->id)->findOrFail($commentId);
        $me = $request->user()->id;

        if ($comment->user_id !== $me && $story->user_id !== $me) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }
        $comment->delete();

        return response()->json(['message' => 'Commentaire supprimé'], 200);
    }

    // Supprime le fichier chez Cloudinary (sans bloquer si ça échoue)
    public static function forgetMedia(Story $story): void
    {
        if (!$story->media_public_id) {
            return;
        }

        if (\App\Services\MediaStore::enabled()) {
            \App\Services\MediaStore::delete($story->media_public_id);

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
