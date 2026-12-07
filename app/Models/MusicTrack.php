<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MusicTrack extends Model
{
    protected $fillable = [
        'artist_id', 'album_id', 'genre_id', 'submitted_by', 'title', 'cover_url', 'duration_seconds',
        'provider', 'external_id', 'source_audio_url', 'waveform', 'status', 'is_active', 'disabled_reason',
        'popularity', 'play_count', 'usage_count', 'released_at',
    ];

    protected $casts = [
        'waveform' => 'array',
        'is_active' => 'boolean',
        'released_at' => 'date',
    ];

    public function artist() { return $this->belongsTo(Artist::class); }
    public function album() { return $this->belongsTo(MusicAlbum::class, 'album_id'); }
    public function genre() { return $this->belongsTo(MusicGenre::class, 'genre_id'); }
    public function licenses() { return $this->hasMany(MusicLicense::class); }
    public function favorites() { return $this->hasMany(MusicFavorite::class); }
    public function usages() { return $this->hasMany(MusicUsage::class); }

    /**
     * Seuls les morceaux avec une licence valable sont jamais proposés ou publiables :
     * publié + actif + licence « active » dans sa période, usage vidéo autorisé, territoire autorisé.
     * Désactiver un morceau (is_active=false) ou révoquer sa licence le retire immédiatement de partout.
     */
    public function scopePlayable(Builder $query, ?string $country = null): Builder
    {
        $now = now();
        return $query
            ->where('music_tracks.status', 'published')
            ->where('music_tracks.is_active', true)
            ->whereHas('licenses', function ($l) use ($now, $country) {
                $l->where('status', 'active')
                    ->where(fn ($x) => $x->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                    ->where(fn ($x) => $x->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
                    ->whereJsonContains('allowed_uses', 'video_sync');
                if ($country) {
                    $l->where(fn ($x) => $x->whereNull('territories')->orWhereJsonContains('territories', strtoupper($country)));
                }
            });
    }

    /** Durée maximale d'extrait autorisée par la licence (null = pas de limite). */
    public function maxClipSeconds(): ?int
    {
        $values = $this->licenses()->where('status', 'active')->whereNotNull('max_clip_seconds')->pluck('max_clip_seconds');
        return $values->isEmpty() ? null : (int) $values->min();
    }
}
