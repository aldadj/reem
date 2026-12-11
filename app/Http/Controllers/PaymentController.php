<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Achat de pièces par Orange Money / Moov Money : l'utilisateur envoie l'argent, donne la référence, l'admin valide. */
class PaymentController extends Controller
{
    private function present(Payment $p): array
    {
        return [
            'id' => $p->id,
            'pack_key' => $p->pack_key,
            'status' => $p->status,
            'coins' => (int) $p->coins,
            'amount_xof' => (int) $p->amount_xof,
            'tx_ref' => $p->tx_ref,
            'operator' => $p->operator,
            'reject_reason' => $p->reject_reason,
            'created_at' => optional($p->created_at)->toIso8601String(),
        ];
    }

    private function receiveInfo(): array
    {
        return [
            'numbers' => config('payments.receive_numbers'),
            'account_name' => (string) config('payments.account_name'),
        ];
    }

    // Étape 1 : choisir une offre. Le prix vient du serveur, jamais de l'application.
    public function checkout(Request $request)
    {
        $data = $request->validate(['pack' => 'required|string|max:24']);
        $pack = collect(config('payments.packs'))->firstWhere('key', $data['pack']);
        if (!$pack) {
            return response()->json(['message' => 'Offre inconnue.'], 422);
        }
        if (empty(config('payments.receive_numbers'))) {
            return response()->json(['message' => 'Les achats ne sont pas encore activés.'], 503);
        }
        $uid = $request->user()->id;

        // On reprend une demande déjà ouverte pour la même offre plutôt que d'en empiler
        $open = Payment::where('user_id', $uid)->whereIn('status', ['pending', 'submitted'])->get();
        $same = $open->firstWhere(fn ($p) => $p->pack_key === $pack['key'] && $p->status === 'pending');
        if ($same) {
            return response()->json($this->present($same) + $this->receiveInfo());
        }
        if ($open->count() >= (int) config('payments.max_open_payments')) {
            return response()->json(['message' => 'Tu as déjà plusieurs paiements en attente de vérification. Patiente qu’ils soient validés.'], 429);
        }
        $today = (int) Payment::where('user_id', $uid)->where('status', 'completed')->where('created_at', '>=', now()->startOfDay())->sum('amount_xof')
            + (int) $open->sum('amount_xof');
        if ($today + (int) $pack['price'] > (int) config('payments.daily_purchase_cap_xof')) {
            return response()->json(['message' => 'Limite d’achat journalière atteinte. Réessaie demain.'], 422);
        }

        $p = Payment::create([
            'user_id' => $uid,
            'pack_key' => $pack['key'],
            'coins' => $pack['coins'],
            'amount_xof' => $pack['price'],
            'status' => 'pending',
            'provider' => 'manual',
        ]);

        return response()->json($this->present($p) + $this->receiveInfo(), 201);
    }

    // Étape 2 : « J'ai payé » avec la référence de la transaction reçue par SMS
    public function submit(Request $request, int $id)
    {
        $data = $request->validate([
            'tx_ref' => ['required', 'string', 'min:6', 'max:40', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'payer_phone' => 'required|string|max:24',
            'operator' => 'nullable|string|max:40',
        ], ['tx_ref.regex' => 'La référence ne doit contenir que des lettres et des chiffres.']);

        $phone = preg_replace('/^(00226|226)/', '', preg_replace('/\D+/', '', $data['payer_phone']));
        if (!preg_match('/^\d{8}$/', $phone)) {
            return response()->json(['message' => 'Numéro invalide : 8 chiffres attendus.'], 422);
        }
        $ref = strtoupper($data['tx_ref']);

        if (Payment::where('tx_ref', $ref)->exists()) {
            return response()->json(['message' => 'Cette référence a déjà été utilisée.'], 409);
        }

        $out = DB::transaction(function () use ($request, $id, $ref, $phone, $data) {
            $p = Payment::where('user_id', $request->user()->id)->lockForUpdate()->find($id);
            if (!$p || $p->status !== 'pending') {
                return null;
            }
            $p->update([
                'status' => 'submitted',
                'tx_ref' => $ref,
                'payer_phone' => $phone,
                'operator' => $data['operator'] ?? null,
                'submitted_at' => now(),
            ]);

            return $p;
        });
        if (!$out) {
            return response()->json(['message' => 'Cette demande n’est plus modifiable.'], 409);
        }

        return response()->json($this->present($out));
    }

    // Annuler une demande pas encore envoyée
    public function cancel(Request $request, int $id)
    {
        $p = Payment::where('user_id', $request->user()->id)->where('status', 'pending')->findOrFail($id);
        $p->update(['status' => 'rejected', 'reject_reason' => 'Annulé par toi']);

        return response()->json($this->present($p));
    }

    public function show(Request $request, int $id)
    {
        $p = Payment::where('user_id', $request->user()->id)->findOrFail($id);

        return response()->json($this->present($p) + ['balance' => (int) WalletService::get($p->user_id)->coins]);
    }

    public function index(Request $request)
    {
        $list = Payment::where('user_id', $request->user()->id)->orderByDesc('id')->limit(20)->get();

        return response()->json($list->map(fn ($p) => $this->present($p))->values());
    }
}
