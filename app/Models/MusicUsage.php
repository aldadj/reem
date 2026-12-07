<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicUsage extends Model
{
    protected $fillable = ['music_track_id', 'video_id', 'user_id', 'start_ms', 'end_ms'];

    public function track() { return $this->belongsTo(MusicTrack::class, 'music_track_id'); }
    public function video() { return $this->belongsTo(Video::class); }
}
