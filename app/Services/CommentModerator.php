<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Filtre anti-spam / insultes pour les commentaires (vidéos et stories).
 * check() renvoie null si le texte est correct, sinon le message d'explication à afficher.
 */
class CommentModerator
{
    // Mots/expressions interdits (comparés sur le texte normalisé : minuscules, sans accents, sans astuces 0/1/3/@…)
    private const BAD_WORDS = [
        // français
        'connard', 'connasse', 'salope', 'salop', 'pute', 'putain', 'encule', 'enculer', 'batard', 'merde', 'fdp',
        'ntm', 'nique', 'niquer', 'tg', 'ta gueule', 'ferme ta gueule', 'pd', 'pede', 'tapette', 'bouffon',
        'abruti', 'debile', 'idiot', 'imbecile', 'cretin', 'stupide', 'ordure', 'degage', 'sale noir', 'sale blanc',
        'sale negre', 'negre', 'bamboula', 'sale arabe', 'sale juif', 'sale race', 'va mourir', 'creve', 'suicide toi',
        'tu es nul', 't es nul', 'trou du cul', 'trouduc', 'couille', 'bite', 'zob', 'chiasse', 'poufiasse', 'grosse vache',
        'sale chien', 'sale con', 'espece de con', 'gros con', 'sale pute',
        // anglais
        'fuck', 'fucking', 'shit', 'bitch', 'asshole', 'dick', 'cunt', 'nigger', 'nigga', 'faggot', 'whore', 'slut',
        'motherfucker', 'kill yourself', 'kys', 'retard', 'bastard',
    ];

    // Phrases typiques d'arnaque / pub
    private const SPAM_PHRASES = [
        'gagne de l argent', 'gagner de l argent', 'gagnez de l argent', 'gagne 100', 'investis', 'investissez',
        'abonne toi', 'abonnez vous', 'abonne-toi', 'follow me', 'follow back', 'f4f', 'sub4sub', 's4s', 'like4like',
        'clique sur le lien', 'clic sur le lien', 'cliquez ici', 'click here', 'link in bio', 'lien en bio',
        'bitcoin', 'crypto', 'forex', 'casino', 'paris sportifs', '1xbet', 'betting', 'cash app', 'dm me', 'inbox moi',
        'contacte moi sur', 'ecris moi sur whatsapp', 'whatsapp', 'telegram', 'free followers', 'followers gratuits',
        'mon compte instagram', 'visitez mon profil', 'visite mon profil', 'regarde mon profil',
    ];

    public static function check(string $text, ?int $userId = null, string $scope = 'comment'): ?string
    {
        $raw = trim($text);
        if ($raw === '') {
            return 'Commentaire vide.';
        }

        $norm = self::normalize($raw);

        // 1. Insultes
        foreach (self::BAD_WORDS as $word) {
            $w = self::normalize($word);
            if ($w === '') {
                continue;
            }
            if (preg_match('/(?<![a-z0-9])' . preg_quote($w, '/') . '(?![a-z0-9])/u', $norm)) {
                return 'Ton commentaire n’a pas été publié : il contient des propos insultants ou offensants.';
            }
        }
        // même chose sans espaces (« c o n n a r d », « p.u.t.e »)
        $squashed = preg_replace('/[^a-z0-9]/', '', $norm);
        foreach (['connard', 'connasse', 'salope', 'encule', 'fuck', 'bitch', 'nigger', 'batard', 'putain', 'asshole'] as $w) {
            if (strlen($squashed) <= 40 && str_contains($squashed, $w)) {
                return 'Ton commentaire n’a pas été publié : il contient des propos insultants ou offensants.';
            }
        }

        // 2. Spam : liens, adresses, numéros de téléphone
        if (preg_match('/(https?:\/\/|www\.|\b[a-z0-9-]+\.(com|net|org|info|xyz|ru|cn|top|club|site|online|link|me|io|co|bf|tk|ml|ga|cf)\b)/i', $raw)) {
            return 'Ton commentaire n’a pas été publié : les liens ne sont pas autorisés.';
        }
        if (preg_match('/(\+?\d[\d\s().-]{7,}\d)/', $raw)) {
            return 'Ton commentaire n’a pas été publié : les numéros de téléphone ne sont pas autorisés.';
        }
        if (preg_match('/@[a-z0-9_.]{3,}/i', $raw) && preg_match('/(insta|snap|tiktok|telegram|whatsapp|fb|facebook)/i', $raw)) {
            return 'Ton commentaire n’a pas été publié : la publicité pour d’autres comptes est interdite.';
        }
        foreach (self::SPAM_PHRASES as $p) {
            if (str_contains($norm, self::normalize($p))) {
                return 'Ton commentaire a été considéré comme du spam et n’a pas été publié.';
            }
        }

        // 3. Spam : lettres/emoji répétés, tout en majuscules, texte sans sens
        if (preg_match('/(.)\1{9,}/u', $raw)) {
            return 'Ton commentaire a été considéré comme du spam et n’a pas été publié.';
        }
        $letters = preg_replace('/[^\p{L}]/u', '', $raw);
        if (mb_strlen($letters) >= 15 && $letters === mb_strtoupper($letters)) {
            return 'Merci de ne pas écrire tout en majuscules.';
        }
        $words = preg_split('/\s+/u', $norm, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) >= 6 && count(array_unique($words)) <= max(1, intdiv(count($words), 4))) {
            return 'Ton commentaire a été considéré comme du spam et n’a pas été publié.';
        }

        // 4. Spam : même texte reposté, ou trop de commentaires en peu de temps
        if ($userId) {
            $hash = md5($norm);
            $keyLast = "cmod:last:$scope:$userId";
            if (Cache::get($keyLast) === $hash) {
                return 'Tu as déjà publié ce commentaire.';
            }
            $keyRate = "cmod:rate:$scope:$userId";
            $count = (int) Cache::get($keyRate, 0);
            if ($count >= 8) {
                return 'Tu commentes trop vite. Patiente un peu.';
            }
            Cache::put($keyLast, $hash, now()->addMinutes(10));
            Cache::put($keyRate, $count + 1, now()->addSeconds(60));
        }

        return null;
    }

    /** minuscules, sans accents, astuces de remplacement (0→o, 1→i, 3→e, 4→a, 5→s, @→a, $→s), lettres étirées réduites. */
    public static function normalize(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ú' => 'u', 'ç' => 'c', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae', '’' => ' ', "'" => ' ',
            '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '!' => 'i',
        ]);
        $s = preg_replace('/(\p{L})\1{2,}/u', '$1$1', $s); // étirements (« connnnard » → « connard »)
        $s = preg_replace('/[^\p{L}0-9\s.\-]/u', ' ', $s);
        $s = str_replace(['.', '-'], ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }
}
