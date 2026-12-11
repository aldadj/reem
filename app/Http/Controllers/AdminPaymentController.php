<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Withdrawal;
use App\Services\ManualPayments;
use Illuminate\Http\Request;

/** Validation des achats de pièces et des retraits. Réservé aux comptes listés dans ADMIN_EMAILS. */
class AdminPaymentController extends Controller
{
    private function guard(Request $r): void
    {
        abort_unless(ManualPayments::isAdmin($r->user()), 403, 'Accès réservé.');
    }

    private function userRow($user): array
    {
        return ['id' => $user->id ?? null, 'name' => $user->name ?? '', 'email' => $user->email ?? ''];
    }

    public function summary(Request $r)
    {
        $this->guard($r);

        return response()->json([
            'payments' => Payment::where('status', 'submitted')->count(),
            'withdrawals' => Withdrawal::where('status', 'pending')->count(),
        ]);
    }

    public function payments(Request $r)
    {
        $this->guard($r);
        $rows = Payment::with('user:id,name,email')->where('status', 'submitted')->orderBy('submitted_at')->limit(100)->get();

        return response()->json($rows->map(fn ($p) => [
            'id' => $p->id,
            'user' => $this->userRow($p->user),
            'coins' => (int) $p->coins,
            'amount_xof' => (int) $p->amount_xof,
            'tx_ref' => $p->tx_ref,
            'payer_phone' => $p->payer_phone,
            'operator' => $p->operator,
            'submitted_at' => optional($p->submitted_at)->toIso8601String(),
        ])->values());
    }

    public function approve(Request $r, int $id)
    {
        $this->guard($r);
        $p = ManualPayments::approve($id, $r->user()->id);

        return $p ? response()->json(['ok' => true]) : response()->json(['message' => 'Déjà traité.'], 409);
    }

    public function reject(Request $r, int $id)
    {
        $this->guard($r);
        $d = $r->validate(['reason' => 'nullable|string|max:200']);
        $p = ManualPayments::reject($id, $r->user()->id, $d['reason'] ?? 'Paiement non retrouvé');

        return $p ? response()->json(['ok' => true]) : response()->json(['message' => 'Déjà traité.'], 409);
    }

    public function withdrawals(Request $r)
    {
        $this->guard($r);
        $rows = Withdrawal::with('user:id,name,email')->where('status', 'pending')->orderBy('id')->limit(100)->get();

        return response()->json($rows->map(fn ($w) => [
            'id' => $w->id,
            'user' => $this->userRow($w->user),
            'payout_xof' => (int) $w->payout_xof,
            'method' => $w->method,
            'phone' => $w->phone,
            'created_at' => optional($w->created_at)->toIso8601String(),
        ])->values());
    }

    public function payWithdrawal(Request $r, int $id)
    {
        $this->guard($r);
        $d = $r->validate(['ref' => 'nullable|string|max:40']);
        $w = ManualPayments::markWithdrawalPaid($id, $r->user()->id, $d['ref'] ?? null);

        return $w ? response()->json(['ok' => true]) : response()->json(['message' => 'Déjà traité.'], 409);
    }

    public function rejectWithdrawal(Request $r, int $id)
    {
        $this->guard($r);
        $d = $r->validate(['reason' => 'nullable|string|max:200']);
        $w = ManualPayments::failWithdrawal($id, $r->user()->id, $d['reason'] ?? 'Retrait refusé');

        return $w ? response()->json(['ok' => true]) : response()->json(['message' => 'Déjà traité.'], 409);
    }
}
