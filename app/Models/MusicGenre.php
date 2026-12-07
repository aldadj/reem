<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicGenre extends Model
{
    protected $fillable = ['name', 'slug', 'jamendo_tags', 'sort_order', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function tracks() { return $this->hasMany(MusicTrack::class, 'genre_id'); }
}
