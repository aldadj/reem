<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;

/** Prévient les abonnés (la notification part aussi en push). */
class FollowerNotifier
{
    /**
     * @param int $quietHours pas deux alertes du même type, du même auteur, dans ce délai
     */
    public static function send(User $actor, string $type, string $subjectType, int $subjectId, string $message, int $quietHours): void
    {
        // Après la réponse : la publication ne doit pas attendre les envois
        dispatch(function () use ($actor, $type, $subjectType, $subjectId, $message, $quietHours) {
            try {
                $recent = UserNotification::where('actor_id', $actor->id)->where('type', $type)
                    ->where('created_at', '>', now()->subHours($quietHours))->pluck('user_id')->flip();

                foreach ($actor->followers()->limit(500)->pluck('users.id') as $userId) {
                    if ($recent->has($userId) || (int) $userId === (int) $actor->id) {
                        continue;
                    }
                    UserNotification::create([
                        'user_id' => $userId,
                        'actor_id' => $actor->id,
                        'type' => $type,
                        'subject_type' => $subjectType,
                        'subject_id' => $subjectId,
                        'message' => $message,
                        'data' => [$subjectType . '_id' => (string) $subjectId],
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('Alerte abonnés : ' . $e->getMessage());
            }
        })->afterResponse();
    }
}
