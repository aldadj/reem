<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotification extends Model
{
    use HasFactory;

    protected $table = 'user_notifications';

    protected $fillable = [
        'user_id',
        'actor_id',
        'type',
        'subject_type',
        'subject_id',
        'message',
        'data',
        'read_at',
        'archived_at',
    ];

    protected $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Chaque notification créée part aussi en push (bannière + son)
        static::created(function (UserNotification $notification) {
            $data = is_array($notification->data) ? $notification->data : (json_decode((string) $notification->data, true) ?: []);
            \App\Services\PushService::toUser(
                (int) $notification->user_id,
                'REEM',
                (string) $notification->message,
                array_merge($data, ['type' => $notification->type, 'notification_id' => $notification->id])
            );
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
