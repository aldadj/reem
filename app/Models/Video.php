<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Video extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'title',
        'description',
        'video_path',
        'thumbnail_path',
        'visibility',
        'is_draft',
        'pinned_at',
        'subtitles',
        'music_track_id',
        'music_title',
        'music_artist',
        'music_cover',
        'music_start_ms',
        'music_end_ms',
        'music_volume',
        'original_volume',
    ];

    /** Les brouillons restent invisibles partout, sauf là où on les demande exprès. */
    protected static function booted(): void
    {
        static::addGlobalScope('published', fn ($query) => $query->where('videos.is_draft', false));
    }

    protected $casts = [
        'pinned_at' => 'datetime',
        'subtitles' => 'array',
    ];

    // Une vidéo appartient à un utilisateur
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Une vidéo contient plusieurs commentaires
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    // Les likes associés à une vidéo
    public function likes(): HasMany
    {
        return $this->hasMany(Like::class);
    }

    // Les reposts associés à une vidéo
    public function reposts(): HasMany
    {
        return $this->hasMany(Repost::class);
    }

    // Les favoris associés à une vidéo
    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }
}
