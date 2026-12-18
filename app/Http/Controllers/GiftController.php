<?php

namespace App\Http\Controllers;

use App\Models\GiftEvent;
use App\Models\Live;
use App\Models\Series;
use App\Models\Video;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Cadeaux sur un live ou sur une vidéo : l'envoyeur paie en pièces, le créateur reçoit des gains en F CFA. */
class GiftController extends Controller
{
    public function send(Request $request)
    {
        $data = $request->validate([
            'gift' => 'required|string|max:24',
            'target_type' => 'required|in:live,video,series',
            'target_id' => 'required|integer',
            'quantity' => 'nullable|integer|min:1|max:99',
        ]);
        $gift = collect(config('payments.gifts'))->firstWhere('key', $data['gift']);
        if (!$gift) {
            return response()->json(['message' => 'Cadeau inconnu.'], 422);
        }
        $qty = (int) ($data['quantity'] ?? 1);
        $me = $request->user();

        if ($data['target_type'] === 'live') {
            $live = Live::active()->find($data['target_id']);
            if (!$live) {
                return response()->json(['message' => 'Ce live est terminé.'], 404);
            }
            $receiverId = (int) $live->user_id;
        } elseif ($data['target_type'] === 'video') {
            $video = Video::find($data['target_id']);
            if (!$video) {
                return response()->json(['message' => 'Vidéo introuvable.'], 404);
            }
            $receiverId = (int) $video->user_id;
        } else {
            $series = Series::where('status', 'published')->find($data['target_id']);
            if (!$series) {
                return response()->json(['message' => 'Mini-drama introuvable.'], 404);
            }
            $receiverId = (int) $series->user_id;
        }
        if ($receiverId === (int) $me->id) {
            return response()->json(['message' => 'Tu ne peux pas t’envoyer un cadeau.'], 422);
        }

        $cost = (int) $gift['coins'] * $qty;
        $earn = WalletService::earningsFor($cost, (float) config('payments.creator_share'));

        try {
            $wallet = DB::transaction(function () use ($me, $receiverId, $gift, $qty, $cost, $earn, $data) {
                $event = GiftEvent::create([
                    'sender_id' => $me->id,
                    'receiver_id' => $receiverId,
                    'gift_key' => $gift['key'],
                    'quantity' => $qty,
                    'coins' => $cost,
                    'earnings_xof' => $earn,
                    'target_type' => $data['target_type'],
                    'target_id' => $data['target_id'],
                ]);
                $label = $gift['name'] . ($qty > 1 ? " ×{$qty}" : '');
                $w = WalletService::spendCoins($me->id, $cost, 'gift_sent', "Cadeau envoyé : {$label}", 'gift', $event->id);
                if ($earn > 0) {
                    WalletService::addEarnings($receiverId, $earn, 'gift_received', "Cadeau reçu : {$label} de {$me->name}", 'gift', $event->id);
                }

                return $w;
            });
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 402) {
                return response()->json(['message' => 'Pas assez de pièces.', 'need_coins' => true], 402);
            }
            throw $e;
        }

        return response()->json([
            'ok' => true,
            'balance' => (int) $wallet->coins,
            'gift' => ['key' => $gift['key'], 'name' => $gift['name'], 'emoji' => $gift['emoji'], 'quantity' => $qty],
            'sender' => ['id' => $me->id, 'name' => $me->name],
        ]);
    }
}
