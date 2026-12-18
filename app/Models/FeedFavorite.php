<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedFavorite extends Model
{
    protected $fillable = ['target_type', 'target_id', 'user_id'];
}
