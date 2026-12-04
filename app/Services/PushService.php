<?php

namespace App\Services;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Notifications push (Firebase Cloud Messaging, API HTTP v1) : bannière en haut de l'écran
 * + son, même quand l'application est fermée.
 * Sans FIREBASE_CREDENTIALS, ne fait rien (l'appli continue de marcher normalement).
 */
class PushService
{
    /** Envoie après la réponse HTTP, sans ralentir l'action de l'utilisateur. */
    public static function toUser(int $userId, string $title, string $body, array $data = []): void
    {
        if (!self::credentials()) {
            return;
        }

        app()->terminating(function () use ($userId, $title, $body, $data) {
            try {
                self::sendNow($userId, $title, $body, $data);
            } catch (\Throwable $e) {
                Log::warning('Push impossible', ['error' => $e->getMessage()]);
            }
        });
    }

    private static function credentials(): ?array
    {
        $raw = config('push.credentials');
        if (!$raw) {
            return null;
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            $json = json_decode((string) base64_decode($raw, true), true);
        }

        return is_array($json) && !empty($json['private_key']) && !empty($json['client_email']) && !empty($json['project_id'])
            ? $json
            : null;
    }

    private static function accessToken(array $cred): ?string
    {
        return Cache::remember('fcm_access_token', 3000, function () use ($cred) {
            $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
            $now = time();
            $tokenUri = $cred['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $input = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
                'iss' => $cred['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            if (!openssl_sign($input, $signature, $cred['private_key'], OPENSSL_ALGO_SHA256)) {
                return null;
            }

            $response = Http::asForm()->timeout(8)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $input . '.' . $b64($signature),
            ]);

            return $response->successful() ? $response->json('access_token') : null;
        });
    }

    private static function sendNow(int $userId, string $title, string $body, array $data): void
    {
        $cred = self::credentials();
        if (!$cred) {
            return;
        }
        $tokens = DeviceToken::where('user_id', $userId)->pluck('token')->all();
        if (!$tokens) {
            return;
        }
        $access = self::accessToken($cred);
        if (!$access) {
            Cache::forget('fcm_access_token');
            return;
        }

        $payloadData = [];
        foreach ($data as $key => $value) {
            $payloadData[(string) $key] = (string) $value;
        }
        $url = "https://fcm.googleapis.com/v1/projects/{$cred['project_id']}/messages:send";

        foreach ($tokens as $token) {
            $response = Http::withToken($access)->timeout(8)->post($url, ['message' => [
                'token' => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => $payloadData ?: new \stdClass(),
                'android' => [
                    'priority' => 'HIGH',
                    'notification' => ['channel_id' => 'reem_default', 'sound' => 'default'],
                ],
                'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
            ]]);

            if (in_array($response->status(), [400, 404], true)
                && str_contains((string) $response->body(), 'UNREGISTERED')
                || $response->status() === 404) {
                DeviceToken::where('token', $token)->delete();
            }
        }
    }
}
