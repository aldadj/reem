<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client PayDunya (https://developers.paydunya.com) :
 *  - encaissement : facture (checkout-invoice) + confirmation ;
 *  - décaissement : envoi d'argent vers Orange Money / Moov (disburse v2).
 * Rien n'est jamais crédité sur la seule parole du téléphone ou du webhook :
 * on redemande TOUJOURS l'état à PayDunya avec nos clés secrètes.
 */
class PayDunya
{
    public static function configured(): bool
    {
        return config('payments.paydunya.master_key') && config('payments.paydunya.private_key') && config('payments.paydunya.token');
    }

    private static function checkoutBase(): string
    {
        return config('payments.paydunya.mode') === 'live'
            ? 'https://app.paydunya.com/api/v1'
            : 'https://app.paydunya.com/sandbox-api/v1';
    }

    private static function headers(): array
    {
        return [
            'PAYDUNYA-MASTER-KEY' => (string) config('payments.paydunya.master_key'),
            'PAYDUNYA-PRIVATE-KEY' => (string) config('payments.paydunya.private_key'),
            'PAYDUNYA-TOKEN' => (string) config('payments.paydunya.token'),
        ];
    }

    /** Vérifie la signature envoyée par PayDunya (SHA-512 de la clé maître). */
    public static function validHash($hash): bool
    {
        if (!is_string($hash) || $hash === '') {
            return false;
        }

        return hash_equals(hash('sha512', (string) config('payments.paydunya.master_key')), $hash);
    }

    /** @return array{token:string,url:string}|null */
    public static function createInvoice(int $amountXof, string $description, array $customData, string $callbackUrl, string $returnUrl, string $cancelUrl): ?array
    {
        try {
            $res = Http::withHeaders(self::headers())->acceptJson()->timeout(25)->post(self::checkoutBase() . '/checkout-invoice/create', [
                'invoice' => ['total_amount' => $amountXof, 'description' => $description],
                'store' => ['name' => (string) config('payments.paydunya.store_name')],
                'custom_data' => $customData,
                'actions' => ['callback_url' => $callbackUrl, 'return_url' => $returnUrl, 'cancel_url' => $cancelUrl],
            ]);
            $json = $res->json();
            if (($json['response_code'] ?? '') === '00' && !empty($json['token']) && !empty($json['response_text'])) {
                return ['token' => $json['token'], 'url' => $json['response_text']];
            }
            Log::warning('PayDunya create invoice refused: ' . $res->body());
        } catch (\Throwable $e) {
            Log::error('PayDunya create invoice: ' . $e->getMessage());
        }

        return null;
    }

    /** État d'une facture : tableau PayDunya (status = pending | completed | cancelled | failed) ou null. */
    public static function confirm(string $token): ?array
    {
        try {
            $res = Http::withHeaders(self::headers())->acceptJson()->timeout(25)->get(self::checkoutBase() . '/checkout-invoice/confirm/' . urlencode($token));
            $json = $res->json();
            if (is_array($json) && isset($json['status'])) {
                return $json;
            }
            Log::warning('PayDunya confirm unexpected: ' . $res->body());
        } catch (\Throwable $e) {
            Log::error('PayDunya confirm: ' . $e->getMessage());
        }

        return null;
    }

    private static function disburse(string $path, array $body): ?array
    {
        try {
            $res = Http::withHeaders(self::headers())->acceptJson()->timeout(30)->post('https://app.paydunya.com/api/v2/disburse/' . $path, $body);
            $json = $res->json();

            return is_array($json) ? $json : ['response_code' => 'http_' . $res->status()];
        } catch (\Throwable $e) {
            Log::error('PayDunya disburse ' . $path . ': ' . $e->getMessage());

            return null; // état inconnu : ne JAMAIS considérer comme un échec définitif
        }
    }

    public static function disburseGetInvoice(string $phone, int $amount, string $mode, string $callbackUrl): ?array
    {
        return self::disburse('get-invoice', [
            'account_alias' => $phone,
            'amount' => $amount,
            'withdraw_mode' => $mode,
            'callback_url' => $callbackUrl,
        ]);
    }

    public static function disburseSubmit(string $disburseToken, string $disburseId): ?array
    {
        return self::disburse('submit-invoice', ['disburse_invoice' => $disburseToken, 'disburse_id' => $disburseId]);
    }

    public static function disburseStatus(string $disburseToken): ?array
    {
        return self::disburse('check-status', ['disburse_invoice' => $disburseToken]);
    }
}
