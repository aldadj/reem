<?php

namespace App\Http\Controllers;

use App\Models\Live;
use App\Services\LiveKitToken;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LiveController extends Controller
{
    private function present(Live $live): array
    {
        return [
            'id' => $live->id,
            'title' => $live->title,
            'viewer_count' => $live->viewer_count,
            'peak_viewers' => $live->peak_viewers,
            'status' => $live->status,
            'started_at' => optional($live->started_at)->toIso8601String(),
            'ended_at' => optional($live->ended_at)->toIso8601String(),
            'user' => $live->user ? [
                'id' => $live->user->id,
                'name' => $live->user->name,
                'profile_photo_path' => $live->user->profile_photo_path,
            ] : null,
        ];
    }

    // Tous les lives en cours (public)
    public function index()
    {
        $lives = Live::active()->with('user:id,name,profile_photo_path')
            ->orderByDesc('viewer_count')->orderByDesc('started_at')->limit(60)->get();

        return response()->json($lives->map(fn ($l) => $this->present($l))->values());
    }

    // Passer en direct
    public function start(Request $request)
    {
        if (!LiveKitToken::configured()) {
            return response()->json(['message' => 'Les lives ne sont pas encore configurés sur le serveur (LIVEKIT_URL, LIVEKIT_API_KEY, LIVEKIT_API_SECRET).'], 503);
        }
        $data = $request->validate(['title' => 'nullable|string|max:120']);
        $user = $request->user();

        // un seul live à la fois par personne
        Live::where('user_id', $user->id)->where('status', 'live')->update(['status' => 'ended', 'ended_at' => now()]);

        $live = Live::create([
            'user_id' => $user->id,
            'title' => $data['title'] ?? null,
            'room' => 'reem-' . $user->id . '-' . Str::lower(Str::random(8)),
            'status' => 'live',
            'started_at' => now(),
            'last_ping_at' => now(),
        ]);
        $live->load('user:id,name,profile_photo_path');
        \App\Services\FollowerNotifier::send($user, 'live', 'live', $live->id, "🔴 {$user->name} est en direct", 1);

        return response()->json([
            'live' => $this->present($live),
            'url' => config('livekit.url'),
            'token' => LiveKitToken::make('u' . $user->id, $user->name, $live->room, true),
        ], 201);
    }

    // Regarder un live
    public function join(Request $request, int $id)
    {
        if (!LiveKitToken::configured()) {
            return response()->json(['message' => 'Les lives ne sont pas configurés.'], 503);
        }
        $live = Live::active()->with('user:id,name,profile_photo_path')->find($id);
        if (!$live) {
            return response()->json(['message' => 'Ce live est terminé.'], 404);
        }
        $user = $request->user('sanctum');
        $identity = $user ? 'u' . $user->id : 'guest-' . Str::lower(Str::random(6));
        $name = $user ? $user->name : 'Invité';

        return response()->json([
            'live' => $this->present($live),
            'url' => config('livekit.url'),
            'token' => LiveKitToken::make($identity, $name, $live->room, false),
        ]);
    }

    // Signal du présentateur (toutes les ~20 s) + nombre de spectateurs
    public function heartbeat(Request $request, int $id)
    {
        $live = Live::where('user_id', $request->user()->id)->where('status', 'live')->findOrFail($id);
        $viewers = max(0, (int) $request->input('viewers', 0));
        $live->update([
            'last_ping_at' => now(),
            'viewer_count' => $viewers,
            'peak_viewers' => max($live->peak_viewers, $viewers),
        ]);

        return response()->json(['ok' => true]);
    }

    public function end(Request $request, int $id)
    {
        $live = Live::where('user_id', $request->user()->id)->findOrFail($id);
        $live->update(['status' => 'ended', 'ended_at' => now()]);

        return response()->json($this->present($live));
    }

    // Historique de mes lives (Outils LIVE)
    public function mine(Request $request)
    {
        $lives = Live::where('user_id', $request->user()->id)->with('user:id,name,profile_photo_path')
            ->orderByDesc('id')->limit(50)->get();

        return response()->json($lives->map(fn ($l) => $this->present($l))->values());
    }
}
