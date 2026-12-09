<?php

namespace App\Services;

/** Jeton d'accès LiveKit (JWT HS256) : aucun paquet supplémentaire nécessaire. */
class LiveKitToken
{
    public static function configured(): bool
    {
        return config('livekit.url') && config('livekit.api_key') && config('livekit.api_secret');
    }

    public static function make(string $identity, string $name, string $room, bool $publish, int $ttl = 14400): string
    {
        $now = time();
        $payload = [
            'iss' => config('livekit.api_key'),
            'sub' => $identity,
            'name' => $name,
            'nbf' => $now - 10,
            'exp' => $now + $ttl,
            'video' => [
                'room' => $room,
                'roomJoin' => true,
                'canPublish' => $publish,
                'canSubscribe' => true,
                'canPublishData' => true,
            ],
        ];
        $b64 = fn ($d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $b64(json_encode($payload));
        $sig = $b64(hash_hmac('sha256', "$head.$body", (string) config('livekit.api_secret'), true));

        return "$head.$body.$sig";
    }
}
