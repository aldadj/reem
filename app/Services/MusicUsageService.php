<?php

namespace App\Services;

use App\Models\MusicTrack;
use App\Models\MusicUsage;
use App\Models\Video;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Règles d'utilisation d'un morceau dans une vidéo : contrôle de licence AVANT la publication,
 * puis enregistrement de l'utilisation (compteur, artiste, passage choisi, volumes).
 */
class MusicUsageService
{
    public static function country(Request $request): ?string
    {
        if (!config('music.enforce_territory', true)) {
            return null;
        }
        $code = strtoupper((string) $request->header('CF-IPCountry', ''));
        return preg_match('/^[A-Z]{2}$/', $code) && !in_array($code, ['XX', 'T1'], true) ? $code : null;
    }

    /**
     * Valide les champs « musique » d'une publication. Retourne null s'il n'y a pas de musique,
     * sinon le morceau (licence valide) et les réglages nettoyés.
     *
     * @return array{track:MusicTrack,start_ms:int,end_ms:int,music_volume:float,original_volume:float}|null
     */
    public function validateForPublish(Request $request): ?array
    {
        if (!$request->filled('music_track_id')) {
            return null;
        }
        $data = $request->validate([
            'music_track_id' => 'required|integer',
            'music_start_ms' => 'nullable|numeric|min:0|max:3600000',
            'music_end_ms' => 'nullable|numeric|min:0|max:3600000',
            'music_volume' => 'nullable|numeric|min:0|max:1',
            'original_volume' => 'nullable|numeric|min:0|max:1',
        ]);

        $track = MusicTrack::playable(self::country($request))->with('artist:id,name')->find($data['music_track_id']);
        if (!$track) {
            throw ValidationException::withMessages([
                'music_track_id' => "Ce son n'est plus disponible. Choisis-en un autre.",
            ]);
        }

        $start = (int) round((float) ($data['music_start_ms'] ?? 0));
        $end = (int) round((float) ($data['music_end_ms'] ?? 0));
        $max = $track->maxClipSeconds();
        if ($end > 0 && $end <= $start) {
            throw ValidationException::withMessages(['music_end_ms' => "Le passage choisi est invalide."]);
        }
        if ($max !== null && $end > 0 && ($end - $start) > $max * 1000) {
            throw ValidationException::withMessages(['music_end_ms' => "La licence de ce son limite l'extrait à {$max} secondes."]);
        }

        return [
            'track' => $track,
            'start_ms' => $start,
            'end_ms' => $end,
            'music_volume' => (float) ($data['music_volume'] ?? 1),
            'original_volume' => (float) ($data['original_volume'] ?? 1),
        ];
    }

    /** Champs à copier sur la vidéo (le titre et l'artiste sont recopiés : pas de jointure à chaque affichage du fil). */
    public function videoFields(array $music): array
    {
        /** @var MusicTrack $t */
        $t = $music['track'];
        return [
            'music_track_id' => $t->id,
            'music_title' => mb_substr($t->title, 0, 255),
            'music_artist' => mb_substr((string) ($t->artist?->name ?? ''), 0, 255),
            'music_cover' => $t->cover_url,
            'music_start_ms' => $music['start_ms'],
            'music_end_ms' => $music['end_ms'],
            'music_volume' => $music['music_volume'],
            'original_volume' => $music['original_volume'],
        ];
    }

    public function record(Video $video, array $music, ?int $userId): void
    {
        MusicUsage::create([
            'music_track_id' => $music['track']->id,
            'video_id' => $video->id,
            'user_id' => $userId,
            'start_ms' => $music['start_ms'],
            'end_ms' => $music['end_ms'],
        ]);
        MusicTrack::whereKey($music['track']->id)->increment('usage_count');
    }
}
