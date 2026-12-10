<?php

namespace App\Services;

use App\Models\Withdrawal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Retrait des gains vers Orange Money / Moov.
 * L'argent est retiré des gains AVANT l'envoi ; si l'envoi échoue de façon certaine,
 * il est rendu. Si le résultat est incertain (réseau coupé), le retrait reste « en cours »
 * et sera réglé par le webhook, le bouton « Actualiser » ou la commande payments:reconcile.
 */
class WithdrawalService
{
    public static function start(Withdrawal $w): Withdrawal
    {
        $base = rtrim((string) config('app.url'), '/');
        $step = PayDunya::disburseGetInvoice($w->phone, (int) $w->payout_xof, $w->method, $base . '/api/webhooks/paydunya-disburse');

        if ($step === null) {
            // état inconnu : rien n'a été créé chez PayDunya à coup sûr → on annule proprement
            return self::fail($w, 'Service de paiement injoignable. Réessaie dans un instant.');
        }
        if (($step['response_code'] ?? '') !== '00' || empty($step['disburse_token'])) {
            $code = (string) ($step['response_code'] ?? '');
            Log::warning('Retrait #' . $w->id . ' refusé : ' . json_encode($step));
            $msg = in_array($code, ['4002', '5000', '401'], true)
                ? 'Les retraits sont momentanément indisponibles. Réessaie plus tard.'
                : 'Retrait refusé par l’opérateur. Vérifie le numéro et le service choisi.';

            return self::fail($w, $msg);
        }

        $w->update(['status' => 'processing', 'disburse_token' => $step['disburse_token']]);

        $submit = PayDunya::disburseSubmit($w->disburse_token, 'reem-w' . $w->id);
        if ($submit !== null && ($submit['response_code'] ?? '') === '00') {
            $w->update(['provider_ref' => (string) ($submit['transaction_id'] ?? $submit['provider_ref'] ?? '')]);
        }

        // Qu'importe la réponse : on demande l'état réel
        return self::refresh($w->fresh());
    }

    /** Demande l'état réel à PayDunya et règle le retrait s'il est terminé. */
    public static function refresh(Withdrawal $w): Withdrawal
    {
        if (!in_array($w->status, ['pending', 'processing'], true) || !$w->disburse_token) {
            return $w;
        }
        $st = PayDunya::disburseStatus($w->disburse_token);
        $status = $st['status'] ?? null;
        if ($status === 'success') {
            return self::finish($w, true, null);
        }
        if ($status === 'failed') {
            return self::finish($w, false, 'L’opérateur n’a pas pu envoyer l’argent.');
        }
        if ($status === 'created') {
            // jamais soumis chez PayDunya : on renvoie avec le même jeton (voir doc PayDunya)
            $submit = PayDunya::disburseSubmit($w->disburse_token, 'reem-w' . $w->id);
            if ($submit !== null && ($submit['response_code'] ?? '') === '00') {
                $w->update(['status' => 'processing']);
            }
        }

        return $w->fresh();
    }

    public static function finish(Withdrawal $w, bool $success, ?string $reason): Withdrawal
    {
        return DB::transaction(function () use ($w, $success, $reason) {
            $row = Withdrawal::lockForUpdate()->find($w->id);
            if (!in_array($row->status, ['pending', 'processing'], true)) {
                return $row; // déjà réglé
            }
            if ($success) {
                $row->update(['status' => 'success']);

                return $row;
            }
            $row->update(['status' => 'failed', 'failure_reason' => $reason]);
            WalletService::addEarnings($row->user_id, (int) $row->amount_xof, 'withdrawal_refund', 'Retrait échoué : remboursé', 'withdrawal', $row->id);

            return $row;
        });
    }

    private static function fail(Withdrawal $w, string $reason): Withdrawal
    {
        return self::finish($w, false, $reason);
    }
}
