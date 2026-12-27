<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\Request;
use App\Models\MessageReaction;
use Cloudinary\Cloudinary;

class ConversationController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $archived = $request->boolean('archived');

        $conversations = Conversation::whereHas('participants', function ($query) use ($userId) {
            $query->where('user_id', $userId);
        })
        ->whereHas('participants', function ($query) use ($userId, $archived) {
            $query->where('users.id', $userId);
            $archived
                ? $query->whereNotNull('conversation_user.archived_at')
                : $query->whereNull('conversation_user.archived_at');
        })
        ->with(['participants', 'messages' => function ($query) {
            $query->latest()->limit(1);
        }])
        ->orderByDesc('updated_at')
        ->get();

        return response()->json($conversations, 200);
    }
    
    public function show(Request $request, int $id)
    {
        $conversation = Conversation::where('id', $id)
            ->whereHas('participants', function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            })
            ->firstOrFail();

        $newlyRead = Message::where('conversation_id', $conversation->id)
            ->where('sender_id', '!=', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
        if ($newlyRead > 0) {
            $conversation->participants()->updateExistingPivot($request->user()->id, [
                'last_read_at' => now(),
            ]);
        }

        $conversation->load(['participants', 'messages.sender', 'messages.replyTo.sender', 'messages.reactions']);

        return response()->json($conversation, 200);
    }

    public function store(Request $request)
    {
        $request->validate([
            'other_user_id' => 'required|integer|exists:users,id',
        ]);

        $currentUserId = $request->user()->id;
        $otherUserId = (int) $request->input('other_user_id');

        if ($otherUserId === $currentUserId) {
            return response()->json(['message' => 'Vous ne pouvez pas démarrer une conversation avec vous-même.'], 422);
        }

        $conversation = Conversation::whereHas('participants', function ($query) use ($currentUserId) {
            $query->where('user_id', $currentUserId);
        })->whereHas('participants', function ($query) use ($otherUserId) {
            $query->where('user_id', $otherUserId);
        })->first();

        if (!$conversation) {
            $conversation = Conversation::create(['created_by' => $currentUserId]);
            $conversation->participants()->attach([$currentUserId, $otherUserId]);
        }

        return response()->json($conversation->load('participants'), 200);
    }

    public function sendMessage(Request $request, int $id)
    {
        $conversation = Conversation::whereHas('participants', function ($query) use ($request, $id) {
            $query->where('conversation_id', $id)
                  ->where('user_id', $request->user()->id);
        })->firstOrFail();

        $request->validate([
            'body' => 'required|string',
            'reply_to_id' => 'nullable|integer',
        ]);
        
        $replyToId = null;
        if ($request->filled('reply_to_id')) {
            $replyToId = Message::where('conversation_id', $conversation->id)
                ->where('id', $request->input('reply_to_id'))
                ->value('id');
        }
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $request->user()->id,
            'body' => $request->input('body'),
            'reply_to_id' => $replyToId,
        ]);

        $conversation->touch();

        // Notification push aux autres participants (bannière + son)
        $sender = $request->user();
        $text = (string) $request->input('body');
        $preview = str_starts_with($text, 'REEM_VIDEO:') ? 'a partagé une vidéo' : mb_strimwidth($text, 0, 120, '…');
        foreach ($conversation->participants()->where('users.id', '!=', $sender->id)->pluck('users.id') as $otherId) {
            \App\Services\PushService::toUser((int) $otherId, $sender->name, $preview, [
                'type' => 'message',
                'conversation_id' => $conversation->id,
            ]);
        }

        return response()->json($message->load('sender', 'replyTo.sender', 'reactions'), 201);

    }

    public function sendVoiceMessage(Request $request, int $id)
    {
        $conversation = Conversation::whereHas('participants', function ($query) use ($request, $id) {
            $query->where('conversation_id', $id)->where('user_id', $request->user()->id);
        })->firstOrFail();

        $data = $request->validate([
            'audio' => 'required|file|mimes:wav,webm,ogg|max:10240',
            'duration_seconds' => 'required|integer|min:1|max:120',
        ]);
        $audio = $request->file('audio');
        $upload = \App\Services\MediaStore::enabled()
            ? \App\Services\MediaStore::upload($audio->getRealPath(), 'reem/messages/voice', $audio->getClientOriginalExtension() ?: 'webm')
            : (new Cloudinary())->uploadApi()->upload($audio->getRealPath(), [
                'resource_type' => 'video',
                'folder' => 'reem/messages/voice',
            ]);

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $request->user()->id,
            'body' => 'REEM_AUDIO:' . json_encode([
                'audio_url' => $upload['secure_url'],
                'duration_seconds' => (int) $data['duration_seconds'],
            ]),
        ]);
        $conversation->touch();

        $sender = $request->user();
        foreach ($conversation->participants()->where('users.id', '!=', $sender->id)->pluck('users.id') as $otherId) {
            \App\Services\PushService::toUser((int) $otherId, $sender->name, 'a envoyé un message vocal', [
                'type' => 'message',
                'conversation_id' => $conversation->id,
            ]);
        }

        return response()->json($message->load('sender', 'replyTo.sender', 'reactions'), 201);
    }

    // Supprime la discussion pour l'utilisateur (l'autre personne la garde).
    // Quand plus personne n'y participe, elle est effacée définitivement.
    public function destroy(Request $request, int $id)
    {
        $conversation = Conversation::where('id', $id)
            ->whereHas('participants', function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            })
            ->firstOrFail();

        $conversation->participants()->detach($request->user()->id);

        if ($conversation->participants()->count() === 0) {
            $conversation->messages()->delete();
            $conversation->delete();
        }

        return response()->json(['message' => 'Discussion supprimée'], 200);
    }

    public function archive(Request $request, int $id)
    {
        $conversation = Conversation::where('id', $id)
            ->whereHas('participants', fn ($query) => $query->where('users.id', $request->user()->id))
            ->firstOrFail();

        $conversation->participants()->updateExistingPivot($request->user()->id, [
            'archived_at' => now(),
        ]);

        return response()->json(['message' => 'Discussion archivée'], 200);
    }

    public function restore(Request $request, int $id)
    {
        $conversation = Conversation::where('id', $id)
            ->whereHas('participants', fn ($query) => $query->where('users.id', $request->user()->id))
            ->firstOrFail();

        $conversation->participants()->updateExistingPivot($request->user()->id, [
            'archived_at' => null,
        ]);

        return response()->json(['message' => 'Discussion restaurée'], 200);
    }

    // Supprimer un de ses messages (pour tout le monde)
public function togglePin(Request $request, int $id)
{
    $message = Message::whereHas('conversation.participants', function ($query) use ($request) {
        $query->where('users.id', $request->user()->id);
    })->findOrFail($id);

    if ($message->deleted_at) {
        return response()->json(['message' => 'Ce message a ete supprime.'], 422);
    }

    $pin = !$message->is_pinned;
    if ($pin) {
        Message::where('conversation_id', $message->conversation_id)
            ->where('id', '!=', $message->id)
            ->update(['is_pinned' => false]);
    }
    $message->update(['is_pinned' => $pin]);

    return response()->json(['id' => $message->id, 'is_pinned' => $pin]);
}

public function destroyMessage(Request $request, int $id)
{
    $message = Message::where('id', $id)->where('sender_id', $request->user()->id)->firstOrFail();

    MessageReaction::where('message_id', $message->id)->delete();
    $message->forceFill(['body' => '', 'deleted_at' => now()])->save();

    return response()->json(['id' => $message->id, 'deleted_at' => $message->deleted_at], 200);
}

// Réagir avec un emoji (re-toucher le même emoji retire la réaction)
public function react(Request $request, int $id)
{
    $data = $request->validate(['emoji' => 'required|string|max:16']);
    $userId = $request->user()->id;

    $message = Message::whereHas('conversation.participants', function ($query) use ($userId) {
        $query->where('users.id', $userId);
    })->findOrFail($id);

    if ($message->deleted_at) {
        return response()->json(['message' => 'Ce message a été supprimé.'], 422);
    }

    $existing = MessageReaction::where('message_id', $message->id)->where('user_id', $userId)->first();
    if ($existing && $existing->emoji === $data['emoji']) {
        $existing->delete();
    } else {
        MessageReaction::updateOrCreate(
            ['message_id' => $message->id, 'user_id' => $userId],
            ['emoji' => $data['emoji']]
        );
    }

    return response()->json(
        MessageReaction::where('message_id', $message->id)->get(['id', 'message_id', 'user_id', 'emoji']),
        200
    );
}

}
