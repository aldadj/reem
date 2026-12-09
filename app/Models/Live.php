<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Live extends Model
{
    protected $fillable = ['user_id', 'title', 'room', 'status', 'viewer_count', 'peak_viewers', 'started_at', 'last_ping_at', 'ended_at'];

    protected $casts = [
        'started_at' => 'datetime',
        'last_ping_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Lives réellement en cours : le présentateur envoie un signal toutes les ~20 s. */
    public function scopeActive($query)
    {
        return $query->where('status', 'live')->where('last_ping_at', '>=', now()->subSeconds(75));
    }
}
