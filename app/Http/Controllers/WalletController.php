<?php

namespace App\Http\Controllers;

use App\Models\Withdrawal;
use App\Models\WalletTransaction;
use App\Models\GiftEvent;
use App\Models\User;
use App\Services\ManualPayments;
use App\Services\WalletService;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    // Solde + réglages utiles à l'application
    public function show(Request $request)
    {
        $w = WalletService::get($request->user()->id);

        return response()->json([
            'coins' => (int) $w->coins,
            'earnings_xof' => (int) $w->earnings,
            'coin_value_xof' => WalletService::coinValue(),
            'min_withdrawal_xof' => (int) config('payments.min_withdrawal_xof'),
            'withdrawal_fee_percent' => (float) config('payments.withdrawal_fee_percent'),
            'withdraw_methods' => config('payments.withdraw_methods'),
            'packs' => config('payments.packs'),
            'has_open_withdrawal' => Withdrawal::where('user_id', $request->user()->id)->whereIn('status', ['pending'])->exists(),
            'is_admin' => ManualPayments::isAdmin($request->user()),
        ]);
    }

    public function transactions(Request $request)
    {
        $list = WalletTransaction::where('user_id', $request->user()->id)
            ->whereNull('hidden_at')->orderByDesc('created_at')->orderByDesc('id')->paginate(40);

        $giftIds = $list->getCollection()->filter(fn ($tx) => $tx->ref_type === 'gift' && $tx->ref_id)->pluck('ref_id')->unique();
        $events = GiftEvent::whereIn('id', $giftIds)->get()->keyBy('id');
        $otherIds = $list->getCollection()->filter(fn ($tx) => $tx->ref_type === 'gift' && $tx->ref_id)
            ->map(function ($tx) use ($events) {
                $event = $events->get($tx->ref_id);
                return $event ? ($tx->type === 'gift_sent' ? $event->receiver_id : $event->sender_id) : null;
            })->filter()->unique();
        $people = User::whereIn('id', $otherIds)->get(['id', 'name', 'username', 'profile_photo_path'])->keyBy('id');
        $list->getCollection()->transform(function ($tx) use ($events, $people) {
            if ($tx->ref_type === 'gift' && ($event = $events->get($tx->ref_id))) {
                $otherId = $tx->type === 'gift_sent' ? $event->receiver_id : $event->sender_id;
                $tx->counterparty = $people->get($otherId);
            }
            return $tx;
        });

        return response()->json($list);
    }

    public function hideTransaction(Request $request, int $id)
    {
        $tx = WalletTransaction::where('user_id', $request->user()->id)->whereNull('hidden_at')->findOrFail($id);
        $tx->hidden_at = now();
        $tx->save();
        return response()->json(['ok' => true]);
    }

    public function clearTransactions(Request $request)
    {
        WalletTransaction::where('user_id', $request->user()->id)->whereNull('hidden_at')->update(['hidden_at' => now()]);
        return response()->json(['ok' => true]);
    }

    // Public : la liste des cadeaux (nom, emoji, prix)
    public function gifts()
    {
        return response()->json(config('payments.gifts'));
    }
}
