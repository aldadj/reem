<?php

namespace App\Http\Controllers;

use App\Models\Withdrawal;
use App\Models\WalletTransaction;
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
        $list = WalletTransaction::where('user_id', $request->user()->id)->orderByDesc('id')->paginate(40);

        return response()->json($list);
    }

    // Public : la liste des cadeaux (nom, emoji, prix)
    public function gifts()
    {
        return response()->json(config('payments.gifts'));
    }
}
