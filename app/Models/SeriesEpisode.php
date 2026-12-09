<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeriesEpisode extends Model
{
    protected $fillable = ['series_id', 'number', 'title', 'video_path', 'thumbnail_path', 'duration_seconds'];

    public function series()
    {
        return $this->belongsTo(Series::class);
    }
}
