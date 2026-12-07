<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Artist extends Model
{
    protected $fillable = ['user_id', 'name', 'slug', 'bio', 'avatar_url', 'country', 'is_verified', 'status', 'provider', 'external_id'];

    protected $casts = ['is_verified' => 'boolean'];

    public function user() { return $this->belongsTo(User::class); }
    public function albums() { return $this->hasMany(MusicAlbum::class); }
    public function tracks() { return $this->hasMany(MusicTrack::class); }
}
