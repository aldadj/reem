<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicAlbum extends Model
{
    protected $fillable = ['artist_id', 'title', 'cover_url', 'type', 'released_at', 'provider', 'external_id'];

    protected $casts = ['released_at' => 'date'];

    public function artist() { return $this->belongsTo(Artist::class); }
    public function tracks() { return $this->hasMany(MusicTrack::class, 'album_id'); }
}
