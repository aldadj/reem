<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

/**
 * Cerveau léger du fil « Pour toi » (pas d'IA lourde : quelques requêtes et du calcul, pour tenir dans 512 Mo).
 *  1. Personnalisation : créateurs suivis + affinités apprises (temps regardé) avec créateurs et hashtags.
 *  2. Qualité d'une vidéo : taux de visionnage, engagement par affichage, abandons rapides.
 *  3. Diffusion progressive : test auprès de TEST_AUDIENCE personnes, puis la vidéo est poussée (ou freinée) selon sa qualité.
 */
class FeedRanker
{
    public const TEST_AUDIENCE = 30;   // nombre d'affichages du « petit groupe » de test
    public const VIRAL_QUALITY = 0.6;  // qualité minimale pour être poussée à tout le monde
    private const HALF_LIFE_DAYS = 21; // les goûts s'effacent doucement

    /** Statistiques de plusieurs vidéos : [video_id => objet]. */
    public static function stats(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        sort($ids);
        $key = 'feed:rank:stats:' . md5(implode(',', $ids));

        // On met en cache des tableaux simples (Laravel ne relit plus les objets stdClass du cache), puis on les remet en objets.
        $rows = Cache::remember($key, 20, function () use ($ids) {
            $out = [];
            foreach (DB::table('video_stats')->whereIn('video_id', $ids)->get() as $r) {
                $out[$r->video_id] = (array) $r;
            }

            return $out;
        });

        return array_map(fn ($r) => (object) $r, is_array($rows) ? $rows : []);
    }

    /** Qualité 0..1 d'une vidéo, ou null tant qu'elle n'a pas assez d'affichages. */
    public static function quality(?object $s, int $likes, int $comments, int $reposts): ?float
    {
        $imp = $s ? (int) $s->impressions : 0;
        if ($imp < self::TEST_AUDIENCE || (int) $s->duration_ms <= 0) {
            return null;
        }
        $watchRatio = min(1.0, $s->watch_ms / max(1, $s->duration_ms));
        $engagement = min(1.0, (($likes * 3 + $comments * 4 + $reposts * 5) / $imp) * 2);
        $skipRate = $s->quick_skips / $imp;

        return 0.55 * $watchRatio + 0.25 * $engagement + 0.20 * (1 - $skipRate);
    }

    /** Bonus (ou malus) de diffusion. Test = bonus fixe ; ensuite il suit la qualité, avec une confiance qui grandit. */
    public static function boost(?object $s, ?float $quality): float
    {
        $imp = $s ? (int) $s->impressions : 0;
        if ($quality === null) {
            return $imp < self::TEST_AUDIENCE ? 0.45 : 0.0; // petit groupe de test : on la montre
        }
        $confidence = min(1.0, log(1 + $imp) / log(1 + 300));

        return ($quality - 0.45) * 1.6 * $confidence;
    }

    /** Profil du spectateur : créateurs suivis + affinités (avec décroissance). */
    public static function profile(?int $userId): array
    {
        $p = ['follows' => [], 'author' => [], 'tag' => []];
        if (!$userId) {
            return $p;
        }
        return Cache::remember("feed:rank:profile:{$userId}", 30, function () use ($userId, $p) {
            $p['follows'] = array_flip(DB::table('follows')->where('follower_id', $userId)->limit(2000)->pluck('following_id')->all());
            $now = time();
            $rows = DB::table('user_affinities')->where('user_id', $userId)->orderByDesc('updated_at')->limit(400)->get();
            foreach ($rows as $r) {
                $days = max(0, ($now - strtotime((string) $r->updated_at)) / 86400);
                $score = $r->score * pow(0.5, $days / self::HALF_LIFE_DAYS);
                $p[$r->kind][$r->item] = $score;
            }

            return $p;
        });
    }

    /** Bonus de personnalisation d'une vidéo pour ce spectateur. */
    public static function personal(array $profile, int $authorId, string $description): float
    {
        $bonus = 0.0;
        if (isset($profile['follows'][$authorId])) {
            $bonus += 0.35;
        }
        $bonus += 0.5 * tanh(($profile['author'][(string) $authorId] ?? 0) / 4);
        $tags = self::tags($description);
        if ($tags) {
            $sum = 0.0;
            foreach ($tags as $t) {
                $sum += tanh(($profile['tag'][$t] ?? 0) / 4);
            }
            $bonus += 0.3 * ($sum / count($tags));
        }

        return $bonus;
    }

    /** Hashtags (max 5) d'un texte. */
    public static function tags(?string $text): array
    {
        if (!$text || !preg_match_all('/#([\p{L}\p{N}_]{2,40})/u', $text, $m)) {
            return [];
        }

        return array_slice(array_values(array_unique(array_map(fn ($t) => mb_strtolower($t), $m[1]))), 0, 5);
    }

    /** Enregistre un visionnage : stats de la vidéo + goûts du spectateur. */
    public static function recordWatch(int $videoId, int $authorId, ?string $description, int $watchedMs, int $durationMs, ?int $viewerId, int $replays = 0): void
    {
        $durationMs = max(0, min($durationMs, 3_600_000));
        $watchedMs = max(0, min($watchedMs, 3_600_000));
        $capped = $durationMs > 0 ? min($watchedMs, 2 * $durationMs) : 0;
        $ratio = $durationMs > 0 ? $capped / $durationMs : 0.0;
        $quick = $watchedMs < 1500;
        $complete = $ratio >= 0.9;

        DB::table('video_stats')->insertOrIgnore(['video_id' => $videoId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('video_stats')->where('video_id', $videoId)->update([
            'impressions' => DB::raw('impressions + 1'),
            'watch_ms' => DB::raw('watch_ms + ' . (int) $capped),
            'duration_ms' => DB::raw('duration_ms + ' . (int) $durationMs),
            'completions' => DB::raw('completions + ' . ($complete ? 1 : 0)),
            'quick_skips' => DB::raw('quick_skips + ' . ($quick ? 1 : 0)),
            'replays' => DB::raw('replays + ' . max(0, $replays)),
            'updated_at' => now(),
        ]);

        if (!$viewerId || $viewerId === $authorId) {
            return;
        }
        // Signal : abandon rapide = négatif ; regardé en entier ou revu = positif
        $signal = $quick ? -0.4 : (min($ratio, 1.5) - 0.4) * 2 + min($replays, 3) * 0.3;
        self::bump($viewerId, 'author', (string) $authorId, $signal);
        foreach (self::tags($description) as $tag) {
            self::bump($viewerId, 'tag', $tag, $signal * 0.6);
        }
    }

    /** Ajoute un signal à une affinité (avec décroissance de l'ancienne valeur). */
    public static function bump(int $userId, string $kind, string $item, float $signal): void
    {
        $row = DB::table('user_affinities')->where(['user_id' => $userId, 'kind' => $kind, 'item' => $item])->first();
        $now = now();
        if ($row) {
            $days = max(0, (time() - strtotime((string) $row->updated_at)) / 86400);
            $score = $row->score * pow(0.5, $days / self::HALF_LIFE_DAYS) + $signal;
            DB::table('user_affinities')->where('id', $row->id)->update(['score' => max(-5, min(20, $score)), 'updated_at' => $now]);
        } else {
            DB::table('user_affinities')->insert(['user_id' => $userId, 'kind' => $kind, 'item' => $item, 'score' => max(-5, min(20, $signal)), 'updated_at' => $now]);
        }
    }
}
