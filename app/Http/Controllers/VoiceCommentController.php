<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\UserNotification;
use App\Models\Video;
use App\Services\MediaStore;
use Cloudinary\Cloudinary;
use Illuminate\Http\Request;

/** Commentaire vocal (30 s) : même format que les messages vocaux. */
class VoiceCommentController extends Controller
{
    public function store(Request $request, int $id)
    {
        $video = Video::findOrFail($id);
        $data = $request->validate([
            'audio' => 'required|file|mimes:wav,webm,ogg,m4a,mp4,aac|max:5120',
            'duration_seconds' => 'required|integer|min:1|max:30',
            'parent_id' => 'nullable|integer',
        ]);
        $parent = $data['parent_id'] ?? null;
        abort_if($parent && !Comment::where('video_id', $id)->whereKey($parent)->exists(), 422);

        $audio = $request->file('audio');
        $upload = MediaStore::enabled()
            ? MediaStore::upload($audio->getRealPath(), 'reem/comments/voice', $audio->getClientOriginalExtension() ?: 'webm')
            : (new Cloudinary())->uploadApi()->upload($audio->getRealPath(), ['resource_type' => 'video', 'folder' => 'reem/comments/voice']);

        $user = $request->user();
        $comment = Comment::create([
            'user_id' => $user->id,
            'video_id' => $id,
            'parent_id' => $parent,
            'comment' => 'REEM_AUDIO:' . json_encode(
                ['audio_url' => $upload['secure_url'], 'duration_seconds' => (int) $data['duration_seconds']],
                JSON_UNESCAPED_SLASHES
            ),
        ]);

        if ((int) $video->user_id !== (int) $user->id) {
            UserNotification::create([
                'user_id' => $video->user_id,
                'actor_id' => $user->id,
                'type' => 'comment',
                'subject_type' => 'video',
                'subject_id' => $id,
                'message' => "{$user->name} a laissé un commentaire vocal",
                'data' => ['video_id' => (string) $id],
            ]);
        }

        return response()->json($comment->load('user'), 201);
    }
}
