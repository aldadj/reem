<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Series extends Model
{
    protected $table = 'series';

    protected $fillable = ['user_id', 'title', 'description', 'cover_path', 'season_number', 'status', 'published_at', 'views_count', 'price_coins', 'free_episodes'];

    protected $casts = ['published_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function episodes()
    {
        return $this->hasMany(SeriesEpisode::class)->orderBy('number');
    }
}
