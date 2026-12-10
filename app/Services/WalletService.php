<?php

namespace App\Services;

use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Toute l'argent de REEM passe ici. Règles :
 *  - chaque fonction doit être appelée DANS une DB::transaction ;
 *  - le portefeuille est verrouillé pendant la modification (pas de double dépense) ;
 *  - chaque mouvement est écrit dans le grand livre.
 */
class WalletService
{
    public static function lock(int $userId): Wallet
    {
        DB::table('wallets')->insertOrIgnore([
            'user_id' => $userId,
            'coins' => 0,
            'earnings' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Wallet::where('user_id', $userId)->lockForUpdate()->firstOrFail();
    }

    public static function get(int $userId): Wallet
    {
        DB::table('wallets')->insertOrIgnore([
            'user_id' => $userId,
            'coins' => 0,
            'earnings' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Wallet::where('user_id', $userId)->firstOrFail();
    }

    public static function addCoins(int $userId, int $amount, string $type, string $desc, ?string $refType = null, ?int $refId = null): Wallet
    {
        return self::move($userId, 'coins', abs($amount), $type, $desc, $refType, $refId);
    }

    public static function spendCoins(int $userId, int $amount, string $type, string $desc, ?string $refType = null, ?int $refId = null): Wallet
    {
        return self::move($userId, 'coins', -abs($amount), $type, $desc, $refType, $refId);
    }

    public static function addEarnings(int $userId, int $amount, string $type, string $desc, ?string $refType = null, ?int $refId = null): Wallet
    {
        return self::move($userId, 'earnings', abs($amount), $type, $desc, $refType, $refId);
    }

    public static function spendEarnings(int $userId, int $amount, string $type, string $desc, ?string $refType = null, ?int $refId = null): Wallet
    {
        return self::move($userId, 'earnings', -abs($amount), $type, $desc, $refType, $refId);
    }

    private static function move(int $userId, string $column, int $delta, string $type, string $desc, ?string $refType, ?int $refId): Wallet
    {
        $wallet = self::lock($userId);
        $new = (int) $wallet->{$column} + $delta;
        if ($new < 0) {
            throw new \RuntimeException($column === 'coins' ? 'Pas assez de pièces.' : 'Solde insuffisant.', 402);
        }
        $wallet->{$column} = $new;
        $wallet->save();

        WalletTransaction::create([
            'user_id' => $userId,
            'currency' => $column === 'coins' ? 'coins' : 'xof',
            'amount' => $delta,
            'balance_after' => $new,
            'type' => $type,
            'description' => $desc,
            'ref_type' => $refType,
            'ref_id' => $refId,
        ]);

        return $wallet;
    }

    public static function coinValue(): int
    {
        return max(1, (int) config('payments.coin_value_xof'));
    }

    /** Gain en F CFA d'un créateur pour [coins] pièces dépensées, selon la part [share]. */
    public static function earningsFor(int $coins, float $share): int
    {
        return (int) floor($coins * self::coinValue() * $share);
    }
}
