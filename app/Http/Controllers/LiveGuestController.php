<?php

namespace App\Http\Controllers;

use App\Models\Live;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Invités d'un live : demande, acceptation par l'hôte, 6 personnes au maximum. */
class LiveGuestController extends Controller
{
    private const MAX_GUESTS = 5; // + l'hôte

    public function index(Request $request, int $id)
    {
        $live = Live::active()->findOrFail($id);
        $me = $request->user()->id;
        $rows = DB::table('live_guests')->join('users', 'users.id', '=', 'live_guests.user_id')
            ->where('live_id', $id)->orderBy('live_guests.created_at')
            ->get(['live_guests.user_id', 'live_guests.status', 'users.name']);

        return response()->json([
            'mine' => $rows->firstWhere('user_id', $me)?->status,
            'guests' => $rows->where('status', 'accepted')->values(),
            'requests' => (int) $live->user_id === (int) $me ? $rows->where('status', 'pending')->values() : [],
        ]);
    }

    public function ask(Request $request, int $id)
    {
        $live = Live::active()->findOrFail($id);
        abort_if((int) $live->user_id === (int) $request->user()->id, 422);
        DB::table('live_guests')->insertOrIgnore([
            'live_id' => $id, 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['ok' => true]);
    }

    public function accept(Request $request, int $id, int $userId)
    {
        $live = $this->hosted($request, $id);
        DB::transaction(function () use ($id, $userId, $live) {
            $count = DB::table('live_guests')->where('live_id', $id)->where('status', 'accepted')->lockForUpdate()->get()->count();
            abort_if($count >= self::MAX_GUESTS, 409, 'Le live est complet (6 personnes).');
            abort_unless(DB::table('live_guests')->where('live_id', $id)->where('user_id', $userId)->exists(), 404);
            abort_unless($this->permit($live->room, $userId, true), 409, 'Cette personne n’est plus dans le live.');
            DB::table('live_guests')->where('live_id', $id)->where('user_id', $userId)->update(['status' => 'accepted', 'updated_at' => now()]);
        });

        return response()->json(['ok' => true]);
    }

    /** L'hôte refuse ou fait descendre quelqu'un ; un invité peut se retirer lui-même. */
    public function remove(Request $request, int $id, int $userId)
    {
        $live = Live::findOrFail($id);
        $me = (int) $request->user()->id;
        abort_unless($me === $userId || $me === (int) $live->user_id, 403);
        $this->permit($live->room, $userId, false);
        DB::table('live_guests')->where('live_id', $id)->where('user_id', $userId)->delete();

        return response()->json(['ok' => true]);
    }

    private function hosted(Request $request, int $id): Live
    {
        $live = Live::active()->findOrFail($id);
        abort_unless((int) $live->user_id === (int) $request->user()->id, 403);

        return $live;
    }

    /** Donne ou retire à un spectateur le droit d'envoyer caméra et micro (API LiveKit). */
    private function permit(string $room, int $userId, bool $publish): bool
    {
        $b64 = fn ($d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $b64(json_encode([
            'iss' => config('livekit.api_key'), 'nbf' => time() - 10, 'exp' => time() + 60,
            'video' => ['room' => $room, 'roomAdmin' => true],
        ]));
        $token = "$head.$body." . $b64(hash_hmac('sha256', "$head.$body", (string) config('livekit.api_secret'), true));
        $base = preg_replace('#^ws#', 'http', rtrim((string) config('livekit.url'), '/'));

        return Http::withToken($token)->timeout(15)->post("$base/twirp/livekit.RoomService/UpdateParticipant", [
            'room' => $room,
            'identity' => 'u' . $userId,
            'permission' => ['canSubscribe' => true, 'canPublish' => $publish, 'canPublishData' => true],
        ])->successful();
    }
}
