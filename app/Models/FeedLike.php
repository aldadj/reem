<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedLike extends Model
{
    protected $fillable = ['target_type', 'target_id', 'user_id'];
}
