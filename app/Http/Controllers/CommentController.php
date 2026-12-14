<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\CommentLike;
use App\Models\Video;
use App\Models\UserNotification;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    // Liste des commentaires d'une vidéo, avec leurs réponses et leurs likes
    public function index(Request $request, int $videoId)
    {
        // Fonctionne avec ou sans middleware auth:sanctum sur la route
        $user = $request->user('sanctum');

        $likedByUser = function ($query) use ($user) {
            $query->where('user_id', $user->id);
        };

        $comments = Comment::where('video_id', $videoId)
            ->whereNull('parent_id')
            ->with([
                'user:id,name,profile_photo_path',
                'replies' => function ($query) use ($user, $likedByUser) {
                    $query->with('user:id,name,profile_photo_path')->withCount('likes');
                    if ($user) {
                        $query->withExists(['likes as liked_by_user' => $likedByUser]);
                    }
                },
            ])
            ->withCount('likes')
            ->when($user, function ($query) use ($likedByUser) {
                $query->withExists(['likes as liked_by_user' => $likedByUser]);
            })
            ->latest()
            ->get();

        return response()->json($comments);
    }

    public function store(Request $request, int $videoId)
    {
        $data = $request->validate([
            'comment' => 'required|string',
            'parent_id' => 'nullable|integer|exists:comments,id',
        ]);

        // Filtre anti-insultes / anti-spam : le commentaire refusé n'est jamais enregistré
        $blocked = \App\Services\CommentModerator::check($data['comment'], $request->user()->id, 'video');
        if ($blocked) {
            return response()->json(['message' => $blocked], 422);
        }

        $parent = null;
        if (!empty($data['parent_id'])) {
            $parent = Comment::where('video_id', $videoId)->findOrFail($data['parent_id']);
            // Un seul niveau : répondre à une réponse la rattache au commentaire principal
            if ($parent->parent_id) {
                $parent = Comment::findOrFail($parent->parent_id);
            }
        }

        $comment = Comment::create([
            'user_id' => $request->user()->id,
            'video_id' => $videoId,
            'parent_id' => $parent?->id,
            'comment' => $data['comment'],
        ]);

        $video = Video::find($videoId);
        if ($video && $video->user_id !== $request->user()->id) {
            UserNotification::create([
                'user_id' => $video->user_id,
                'actor_id' => $request->user()->id,
                'type' => 'comment',
                'subject_type' => 'video',
                'subject_id' => $video->id,
                'message' => "{$request->user()->name} a commenté votre vidéo.",
                'data' => json_encode(['video_id' => $video->id, 'comment_id' => $comment->id]),
            ]);
        }

        // Prévenir l'auteur du commentaire auquel on répond (s'il est différent)
        if ($parent && $parent->user_id !== $request->user()->id
            && (!$video || $parent->user_id !== $video->user_id)) {
            UserNotification::create([
                'user_id' => $parent->user_id,
                'actor_id' => $request->user()->id,
                'type' => 'comment',
                'subject_type' => 'video',
                'subject_id' => $videoId,
                'message' => "{$request->user()->name} a répondu à votre commentaire.",
                'data' => json_encode(['video_id' => $videoId, 'comment_id' => $comment->id]),
            ]);
        }

        return response()->json(
            $comment->load('user:id,name,profile_photo_path')->loadCount('likes'),
            201
        );
    }

    // Aimer / ne plus aimer un commentaire
    public function toggleLike(Request $request, int $id)
    {
        $comment = Comment::findOrFail($id);
        $userId = $request->user()->id;

        $existing = CommentLike::where('comment_id', $comment->id)
            ->where('user_id', $userId)
            ->first();

        if ($existing) {
            $existing->delete();
            $liked = false;
        } else {
            CommentLike::create([
                'comment_id' => $comment->id,
                'user_id' => $userId,
            ]);
            $liked = true;
        }

        return response()->json([
            'liked' => $liked,
            'likes_count' => CommentLike::where('comment_id', $comment->id)->count(),
        ], 200);
    }

    // Supprimer un commentaire : son auteur, ou le propriétaire de la vidéo
public function destroy(Request $request, int $id)
{
    $comment = Comment::with('video:id,user_id')->findOrFail($id);
    $user = $request->user();

    $isAuthor = $comment->user_id === $user->id;
    $isVideoOwner = $comment->video && $comment->video->user_id === $user->id;
    if (!$isAuthor && !$isVideoOwner) {
        return response()->json(['message' => 'Non autorisé'], 403);
    }

    Comment::where('parent_id', $comment->id)->delete();
    $comment->delete();

    return response()->json(['message' => 'Commentaire supprimé'], 200);
}

}
