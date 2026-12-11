<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Withdrawal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Validation manuelle des achats de pièces et des retraits. Chaque action est atomique et ne peut se faire qu'une fois. */
class ManualPayments
{
    public static function approve(int $paymentId, int $adminId): ?Payment
    {
        return DB::transaction(function () use ($paymentId, $adminId) {
            $p = Payment::lockForUpdate()->find($paymentId);
            if (!$p || $p->status !== 'submitted') {
                return null; // déjà traité (ou jamais soumis) : on ne crédite jamais deux fois
            }
            $p->update(['status' => 'completed', 'processed_at' => now(), 'reviewed_by' => $adminId, 'reviewed_at' => now()]);
            WalletService::addCoins($p->user_id, (int) $p->coins, 'purchase', "Achat de {$p->coins} pièces", 'payment', $p->id);
            Log::info("ADMIN #{$adminId} a validé le paiement #{$p->id} ({$p->amount_xof} F, réf {$p->tx_ref})");

            return $p;
        });
    }

    public static function reject(int $paymentId, int $adminId, string $reason): ?Payment
    {
        return DB::transaction(function () use ($paymentId, $adminId, $reason) {
            $p = Payment::lockForUpdate()->find($paymentId);
            if (!$p || !in_array($p->status, ['submitted', 'pending'], true)) {
                return null;
            }
            $p->update(['status' => 'rejected', 'reject_reason' => mb_substr($reason, 0, 200), 'reviewed_by' => $adminId, 'reviewed_at' => now()]);
            Log::info("ADMIN #{$adminId} a refusé le paiement #{$p->id} : {$reason}");

            return $p;
        });
    }

    /** L'admin a envoyé l'argent au créateur. */
    public static function markWithdrawalPaid(int $id, int $adminId, ?string $ref): ?Withdrawal
    {
        return DB::transaction(function () use ($id, $adminId, $ref) {
            $w = Withdrawal::lockForUpdate()->find($id);
            if (!$w || $w->status !== 'pending') {
                return null;
            }
            $w->update(['status' => 'success', 'paid_by' => $adminId, 'paid_at' => now(), 'admin_ref' => $ref ? mb_substr($ref, 0, 40) : null]);
            Log::info("ADMIN #{$adminId} a payé le retrait #{$w->id} ({$w->payout_xof} F vers {$w->phone})");

            return $w;
        });
    }

    /** Retrait refusé ou annulé : les gains sont rendus. */
    public static function failWithdrawal(int $id, ?int $adminId, string $reason): ?Withdrawal
    {
        return DB::transaction(function () use ($id, $adminId, $reason) {
            $w = Withdrawal::lockForUpdate()->find($id);
            if (!$w || $w->status !== 'pending') {
                return null;
            }
            $w->update(['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 200), 'paid_by' => $adminId, 'paid_at' => now()]);
            WalletService::addEarnings($w->user_id, (int) $w->amount_xof, 'withdrawal_refund', 'Retrait annulé : remboursé', 'withdrawal', $w->id);
            Log::info('Retrait #' . $w->id . ' annulé (' . $reason . ')' . ($adminId ? " par admin #{$adminId}" : ''));

            return $w;
        });
    }

    public static function isAdmin($user): bool
    {
        if (!$user || empty($user->email)) {
            return false;
        }

        return in_array(strtolower(trim($user->email)), config('payments.admin_emails', []), true);
    }
}
