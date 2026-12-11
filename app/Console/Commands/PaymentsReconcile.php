<?php

namespace App\Console\Commands;

use App\Http\Controllers\MarketController;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Console\Command;

/**
 * Filet de sécurité (à lancer toutes les 10 minutes) :
 *  - demandes d'achat abandonnées par le client (fermées) ;
 *  - commandes expédiées depuis longtemps sans confirmation : l'argent est versé au vendeur.
 */
class PaymentsReconcile extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Règle les paiements, retraits et commandes en attente';

    public function handle(): int
    {
        $n = 0;
        // Demandes d'achat jamais complétées par le client : on les ferme
        $n += Payment::where('status', 'pending')->where('created_at', '<', now()->subHours(max(1, (int) config('payments.payment_expire_hours'))))
            ->update(['status' => 'rejected', 'reject_reason' => 'Expiré']);
        $days = max(1, (int) config('payments.order_auto_release_days'));
        foreach (Order::where('status', 'shipped')->where('shipped_at', '<', now()->subDays($days))->limit(100)->get() as $o) {
            MarketController::complete($o->id, true);
            $n++;
        }
        $this->info("{$n} élément(s) vérifié(s).");

        return self::SUCCESS;
    }
}
