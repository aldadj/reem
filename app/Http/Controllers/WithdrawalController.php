<?php

namespace App\Http\Controllers;

use App\Models\Withdrawal;
use App\Services\PayDunya;
use App\Services\WalletService;
use App\Services\WithdrawalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WithdrawalController extends Controller
{
    private function present(Withdrawal $w): array
    {
        return [
            'id' => $w->id,
            'amount_xof' => (int) $w->amount_xof,
            'fee_xof' => (int) $w->fee_xof,
            'payout_xof' => (int) $w->payout_xof,
            'method' => $w->method,
            'phone' => $w->phone,
            'status' => $w->status,
            'failure_reason' => $w->failure_reason,
            'created_at' => optional($w->created_at)->toIso8601String(),
        ];
    }

    public function index(Request $request)
    {
        $list = Withdrawal::where('user_id', $request->user()->id)->orderByDesc('id')->limit(30)->get();

        return response()->json($list->map(fn ($w) => $this->present($w))->values());
    }

    public function store(Request $request)
    {
        if (!PayDunya::configured()) {
            return response()->json(['message' => 'Les retraits ne sont pas encore activés.'], 503);
        }
        $methods = collect(config('payments.withdraw_methods'))->pluck('key')->all();
        $data = $request->validate([
            'amount' => 'required|integer|min:1',
            'method' => 'required|string|in:' . implode(',', $methods),
            'phone' => 'required|string|max:24',
        ]);

        // Numéro burkinabè : 8 chiffres (on accepte +226 / 00226 / espaces)
        $phone = preg_replace('/\D+/', '', $data['phone']);
        $phone = preg_replace('/^(00226|226)/', '', $phone);
        if (!preg_match('/^\d{8}$/', $phone)) {
            return response()->json(['message' => 'Numéro invalide : 8 chiffres attendus.'], 422);
        }

        $amount = (int) $data['amount'];
        $min = (int) config('payments.min_withdrawal_xof');
        if ($amount < $min) {
            return response()->json(['message' => "Retrait minimum : {$min} F."], 422);
        }
        $fee = (int) ceil($amount * (float) config('payments.withdrawal_fee_percent') / 100);
        $payout = $amount - $fee;
        if ($payout < 1) {
            return response()->json(['message' => 'Montant trop faible.'], 422);
        }

        $me = $request->user();
        try {
            $w = DB::transaction(function () use ($me, $amount, $fee, $payout, $data, $phone) {
                $wallet = WalletService::lock($me->id); // verrou : pas deux retraits en même temps
                if (Withdrawal::where('user_id', $me->id)->whereIn('status', ['pending', 'processing'])->exists()) {
                    throw new \RuntimeException('Un retrait est déjà en cours.', 409);
                }
                if ((int) $wallet->earnings < $amount) {
                    throw new \RuntimeException('Solde insuffisant.', 402);
                }
                $w = Withdrawal::create([
                    'user_id' => $me->id,
                    'amount_xof' => $amount,
                    'fee_xof' => $fee,
                    'payout_xof' => $payout,
                    'method' => $data['method'],
                    'phone' => $phone,
                    'status' => 'pending',
                ]);
                WalletService::spendEarnings($me->id, $amount, 'withdrawal', "Retrait de {$amount} F vers {$phone}", 'withdrawal', $w->id);

                return $w;
            });
        } catch (\RuntimeException $e) {
            if (in_array($e->getCode(), [402, 409], true)) {
                return response()->json(['message' => $e->getMessage()], (int) $e->getCode());
            }
            throw $e;
        }

        $w = WithdrawalService::start($w);

        return response()->json($this->present($w), $w->status === 'failed' ? 422 : 201);
    }

    // « Actualiser » : redemande l'état à PayDunya
    public function refresh(Request $request, int $id)
    {
        $w = Withdrawal::where('user_id', $request->user()->id)->findOrFail($id);
        $w = WithdrawalService::refresh($w);

        return response()->json($this->present($w));
    }

    // Appelé par PayDunya quand le retrait est terminé
    public function callback(Request $request)
    {
        $data = $request->input('data', $request->all());
        if (!is_array($data) || !PayDunya::validHash($data['hash'] ?? null)) {
            Log::warning('Webhook retrait rejeté (signature)');

            return response('forbidden', 403);
        }
        $token = $data['token'] ?? ($data['disburse_invoice'] ?? null);
        $w = $token ? Withdrawal::where('disburse_token', $token)->first() : null;
        if ($w) {
            WithdrawalService::refresh($w); // on redemande l'état réel, on ne croit pas le message
        }

        return response('ok', 200);
    }
}
