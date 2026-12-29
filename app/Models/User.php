<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\UserNotification;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'profile_photo_path',
        'cover_photo_path',
        'username',
        'bio',
        'website',
        'signed_up_with_google',
        'is_verified',
    ];

    // Ajouté automatiquement au JSON : badge « créateur »
    protected $appends = ['is_creator'];

    // Créateur = au moins 10 vidéos publiques (résultat gardé 10 min pour ne pas ralentir les listes)
    public function getIsCreatorAttribute(): bool
    {
        if (!$this->exists) {
            return false;
        }
        return \Illuminate\Support\Facades\Cache::remember('creator:' . $this->id, 600, function () {
            return $this->videos()->where(function ($q) {
                $q->whereNull('visibility')->orWhere('visibility', 'public');
            })->count() >= 10;
        });
    }
    protected $hidden = ['password', 'remember_token'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'signed_up_with_google' => 'boolean',
            'is_verified' => 'boolean',
            'password' => 'hashed',
        ];
    }

    // Un utilisateur peut publier plusieurs vidéos
    public function videos()
    {
        return $this->hasMany(Video::class);
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    public function notifications()
    {
        return $this->hasMany(UserNotification::class);
    }

    public function followers()
    {
        return $this->belongsToMany(User::class, 'follows', 'following_id', 'follower_id')
            ->withTimestamps();
    }

    public function following()
    {
        return $this->belongsToMany(User::class, 'follows', 'follower_id', 'following_id')
            ->withTimestamps();
    }

    public function conversations()
    {
        return $this->belongsToMany(Conversation::class, 'conversation_user')
            ->withPivot(['last_read_at'])
            ->withTimestamps();
    }

    public function messages()
    {
        return $this->hasMany(Message::class, 'sender_id');
    }
}
