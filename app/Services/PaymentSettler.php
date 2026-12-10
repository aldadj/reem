<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Transforme un paiement PayDunya réussi en pièces — une seule fois, même si le webhook arrive 3 fois. */
class PaymentSettler
{
    public static function settle(Payment $p): Payment
    {
        if ($p->status !== 'pending' || !$p->provider_token) {
            return $p;
        }

        $c = PayDunya::confirm($p->provider_token);
        if (!$c) {
            return $p; // PayDunya injoignable : on réessaiera
        }
        $status = $c['status'] ?? 'pending';

        if ($status === 'completed') {
            $paid = (int) ($c['invoice']['total_amount'] ?? 0);
            if ($paid > 0 && $paid !== (int) $p->amount_xof) {
                Log::error("Paiement #{$p->id} : montant payé {$paid} différent de {$p->amount_xof}");
                $p->update(['status' => 'failed']);

                return $p->fresh();
            }

            return DB::transaction(function () use ($p) {
                $row = Payment::lockForUpdate()->find($p->id);
                if ($row->status !== 'pending') {
                    return $row; // déjà traité
                }
                $row->update(['status' => 'completed', 'processed_at' => now()]);
                WalletService::addCoins($row->user_id, (int) $row->coins, 'purchase', "Achat de {$row->coins} pièces", 'payment', $row->id);

                return $row;
            });
        }

        if (in_array($status, ['cancelled', 'failed'], true)) {
            $p->update(['status' => $status]);
        }

        return $p->fresh();
    }
}
