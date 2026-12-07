<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicFavorite extends Model
{
    protected $fillable = ['user_id', 'music_track_id'];

    public function user() { return $this->belongsTo(User::class); }
    public function track() { return $this->belongsTo(MusicTrack::class, 'music_track_id'); }
}
