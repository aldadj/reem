<?php

namespace App\Console\Commands;

use App\Http\Controllers\MarketController;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Withdrawal;
use App\Services\PaymentSettler;
use App\Services\WithdrawalService;
use Illuminate\Console\Command;

/**
 * Filet de sécurité (à lancer toutes les 10 minutes) :
 *  - paiements restés « en attente » alors que le client a payé ;
 *  - retraits restés « en cours » ;
 *  - commandes expédiées depuis longtemps sans confirmation : l'argent est versé au vendeur.
 */
class PaymentsReconcile extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Règle les paiements, retraits et commandes en attente';

    public function handle(): int
    {
        $n = 0;
        foreach (Payment::where('status', 'pending')->whereNotNull('provider_token')->where('created_at', '>', now()->subDays(2))->limit(100)->get() as $p) {
            PaymentSettler::settle($p);
            $n++;
        }
        foreach (Withdrawal::whereIn('status', ['pending', 'processing'])->whereNotNull('disburse_token')->limit(100)->get() as $w) {
            WithdrawalService::refresh($w);
            $n++;
        }
        // Retrait jamais parti chez PayDunya (plantage au mauvais moment) : on rend l'argent
        foreach (Withdrawal::where('status', 'pending')->whereNull('disburse_token')->where('created_at', '<', now()->subMinutes(10))->limit(100)->get() as $w) {
            WithdrawalService::finish($w, false, 'Retrait non envoyé : remboursé.');
            $n++;
        }
        $days = max(1, (int) config('payments.order_auto_release_days'));
        foreach (Order::where('status', 'shipped')->where('shipped_at', '<', now()->subDays($days))->limit(100)->get() as $o) {
            MarketController::complete($o->id, true);
            $n++;
        }
        $this->info("{$n} élément(s) vérifié(s).");

        return self::SUCCESS;
    }
}
