<?php

namespace App\Services;

use App\Models\AuthCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Codes à 6 chiffres : stockés hachés, 10 minutes, 5 essais, 1 code par minute, 5 codes par heure et par e-mail. */
class AuthCodes
{
    public const TTL_MINUTES = 10;
    public const MAX_ATTEMPTS = 5;

    private static function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /** @return array{ok:bool,message?:string,ticket?:string,code?:string} */
    public static function issue(string $email, string $purpose, array $payload = [], ?int $userId = null): array
    {
        $recent = AuthCode::where('email', $email)->where('purpose', $purpose)->where('created_at', '>=', now()->subHour());
        if ((clone $recent)->count() >= 5) {
            return ['ok' => false, 'message' => 'Trop de demandes. Réessaie dans une heure.'];
        }
        $last = (clone $recent)->orderByDesc('id')->first();
        if ($last && $last->created_at->gt(now()->subSeconds(60))) {
            return ['ok' => false, 'message' => 'Patiente une minute avant de redemander un code.'];
        }

        AuthCode::where('email', $email)->where('purpose', $purpose)->whereNull('used_at')->update(['used_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $ticket = Str::random(48);
        AuthCode::create([
            'email' => $email,
            'purpose' => $purpose,
            'ticket_hash' => hash('sha256', $ticket),
            'code_hash' => self::hashCode($code),
            'user_id' => $userId,
            'payload' => $payload,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        return ['ok' => true, 'ticket' => $ticket, 'code' => $code];
    }

    /** Vérifie le code ; en cas de succès le code est consommé. @return array{ok:bool,message?:string,row?:AuthCode} */
    public static function check(string $ticket, string $purpose, string $code): array
    {
        $bad = ['ok' => false, 'message' => 'Code invalide ou expiré.'];

        return DB::transaction(function () use ($ticket, $purpose, $code, $bad) {
            $row = AuthCode::where('ticket_hash', hash('sha256', $ticket))->where('purpose', $purpose)->lockForUpdate()->first();
            if (!$row || $row->used_at || $row->expires_at->isPast()) {
                return $bad;
            }
            if ($row->attempts >= self::MAX_ATTEMPTS) {
                $row->update(['used_at' => now()]);

                return ['ok' => false, 'message' => 'Trop d’essais. Demande un nouveau code.'];
            }
            $row->increment('attempts');
            if (!hash_equals($row->code_hash, self::hashCode(trim($code)))) {
                return ['ok' => false, 'message' => 'Code incorrect (' . max(0, self::MAX_ATTEMPTS - $row->attempts) . ' essai(s) restant(s)).'];
            }
            $row->update(['used_at' => now()]);

            return ['ok' => true, 'row' => $row];
        });
    }

    public static function findByTicket(string $ticket): ?AuthCode
    {
        return AuthCode::where('ticket_hash', hash('sha256', $ticket))->where('created_at', '>=', now()->subHours(2))->first();
    }
}
