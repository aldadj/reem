<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicLicense extends Model
{
    protected $fillable = [
        'music_track_id', 'type', 'status', 'licensor', 'rights_holders', 'territories', 'allowed_uses',
        'starts_at', 'ends_at', 'max_clip_seconds', 'restrictions', 'source_url', 'reference',
    ];

    protected $casts = [
        'rights_holders' => 'array',
        'territories' => 'array',
        'allowed_uses' => 'array',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function track() { return $this->belongsTo(MusicTrack::class, 'music_track_id'); }
}
