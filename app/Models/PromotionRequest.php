<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromotionRequest extends Model
{
    protected $fillable = ['user_id', 'video_id', 'budget', 'days', 'status', 'note'];
}
