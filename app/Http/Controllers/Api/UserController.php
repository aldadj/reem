<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Video;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    public function following(Request $request)
    {
        return response()->json(
            $request->user()->following()
                ->select('users.id', 'users.name', 'users.profile_photo_path')
                ->orderBy('users.name')
                ->get(),
            200,
        );
    }

    public function show(Request $request, int $id)
    {
        $user = User::findOrFail($id);
        // Fonctionne avec ou sans middleware auth:sanctum sur la route
        $currentUser = $request->user('sanctum');
        $isFollowing = false;
        $followsMe = false;

        if ($currentUser) {
            $isFollowing = $currentUser->following()->where('following_id', $user->id)->exists();
            // Cette personne me suit-elle ? (« Suivre en retour » / « Amis »)
            $followsMe = $user->following()->where('following_id', $currentUser->id)->exists();
        }

        $totalLikesCount = Video::where('user_id', $user->id)
            ->withCount('likes')
            ->get()
            ->sum('likes_count');

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'bio' => $user->bio,
            'website' => $user->website,
            'profile_photo_path' => $user->profile_photo_path,
            'cover_photo_path' => $user->cover_photo_path,
            'videos_count' => $user->videos()->count(),
            'followers_count' => $user->followers()->count(),
            'following_count' => $user->following()->count(),
            'total_likes_count' => $totalLikesCount,
            'is_following' => $isFollowing,
            'follows_me' => $followsMe,
            'is_verified' => (bool) $user->is_verified,
            'is_creator' => (bool) $user->is_creator,
        ] + ($currentUser && $currentUser->id === $user->id ? ['email' => $user->email] : []), 200);
    }

    /** Notifie les profils consultés volontairement par un membre actif. */
    public function trackProfileView(Request $request, int $id)
    {
        $viewer = $request->user();
        $profile = User::findOrFail($id);
        if ((int) $viewer->id === (int) $profile->id || $viewer->following()->count() < 2) {
            return response()->json(['notified' => false]);
        }

        $alreadyNotified = UserNotification::where('user_id', $profile->id)
            ->where('actor_id', $viewer->id)
            ->where('type', 'profile_view')
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if (!$alreadyNotified) {
            UserNotification::create([
                'user_id' => $profile->id,
                'actor_id' => $viewer->id,
                'type' => 'profile_view',
                'subject_type' => 'user',
                'subject_id' => $profile->id,
                'message' => "{$viewer->name} a consulté votre profil.",
                'data' => ['user_id' => $viewer->id, 'profile_id' => $profile->id],
            ]);
        }

        return response()->json(['notified' => !$alreadyNotified]);
    }

    public function toggleFollow(Request $request, int $id)
    {
        $user = $request->user();
        $target = User::findOrFail($id);

        if ($user->id === $target->id) {
            return response()->json(['message' => 'Vous ne pouvez pas vous abonner à votre propre compte.'], 400);
        }

        $isFollowing = $user->following()->where('following_id', $target->id)->exists();

        if ($isFollowing) {
            $user->following()->detach($target->id);
            $isFollowing = false;
        } else {
            $user->following()->attach($target->id);
            $isFollowing = true;

            UserNotification::create([
                'user_id' => $target->id,
                'actor_id' => $user->id,
                'type' => 'follow',
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'message' => "{$user->name} a commencé à vous suivre.",
                'data' => json_encode(['user_id' => $user->id]),
            ]);
        }

        return response()->json([
            'following' => $isFollowing,
            'follows_me' => $target->following()->where('following_id', $user->id)->exists(),
            'followers_count' => $target->followers()->count(),
        ], 200);
    }

    // Recherche de personnes (nom ou @nom d'utilisateur) pour écrire un message
    public function search(Request $request)
    {
        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) < 2) {
            return response()->json([], 200);
        }

        $users = User::where('id', '!=', $request->user()->id)
            ->where(function ($query) use ($term) {
                $query->where('name', 'like', "%{$term}%")
                    ->orWhere('username', 'like', "%{$term}%");
            })
            ->select('id', 'name', 'username', 'profile_photo_path')
            ->orderBy('name')
            ->limit(20)
            ->get();

        return response()->json($users, 200);
    }

    // Amis = personnes que je suis ET qui me suivent aussi.
    // Triés : les plus récemment contactés dans la messagerie d'abord.
    public function friends(Request $request)
    {
        $user = $request->user();

        $friendIds = $user->following()->pluck('users.id')
            ->intersect($user->followers()->pluck('users.id'))
            ->values();

        $friends = User::whereIn('id', $friendIds)
            ->select('id', 'name', 'username', 'profile_photo_path')
            ->get();

        $lastContact = [];
        foreach ($user->conversations()->with('participants:id')->get() as $conversation) {
            foreach ($conversation->participants as $participant) {
                if ($participant->id !== $user->id) {
                    $lastContact[$participant->id] = max(
                        $lastContact[$participant->id] ?? 0,
                        $conversation->updated_at?->timestamp ?? 0
                    );
                }
            }
        }

        return response()->json(
            $friends->sortByDesc(fn ($friend) => $lastContact[$friend->id] ?? 0)->values()->all(),
            200
        );
    }

    /**
     * GET /users/{id}/connections?type=following|followers|friends|suggested&q=
     * Listes « Suivis / Abonnés / Amis / Suggestions » d'un profil (avec ou sans connexion).
     */
    public function connections(Request $request, int $id)
    {
        $target = User::findOrFail($id);
        $viewer = $request->user('sanctum');

        $type = (string) $request->query('type', 'followers');
        if (!in_array($type, ['following', 'followers', 'friends', 'suggested'], true)) {
            $type = 'followers';
        }
        $term = trim((string) $request->query('q', ''));

        $followingIds = $target->following()->pluck('users.id');
        $followerIds = $target->followers()->pluck('users.id');
        $friendIds = $followingIds->intersect($followerIds)->values();

        $counts = [
            'following' => $followingIds->count(),
            'followers' => $followerIds->count(),
            'friends' => $friendIds->count(),
        ];

        if ($type === 'following') {
            $ids = $followingIds->all();
        } elseif ($type === 'followers') {
            $ids = $followerIds->all();
        } elseif ($type === 'friends') {
            $ids = $friendIds->all();
        } else {
            // Suggestions : les comptes suivis par les personnes que je suis, puis les plus populaires
            $base = $viewer ?? $target;
            $mine = $base->following()->pluck('users.id')->all();
            $exclude = array_values(array_unique(array_merge($mine, [$base->id, $target->id])));

            $ids = [];
            if (!empty($mine)) {
                $ids = DB::table('follows')
                    ->whereIn('follower_id', $mine)
                    ->whereNotIn('following_id', $exclude)
                    ->select('following_id', DB::raw('count(*) as c'))
                    ->groupBy('following_id')
                    ->orderByDesc('c')
                    ->limit(40)
                    ->pluck('following_id')
                    ->all();
            }
            if (count($ids) < 30) {
                $popular = DB::table('follows')
                    ->whereNotIn('following_id', array_merge($exclude, $ids))
                    ->select('following_id', DB::raw('count(*) as c'))
                    ->groupBy('following_id')
                    ->orderByDesc('c')
                    ->limit(30 - count($ids))
                    ->pluck('following_id')
                    ->all();
                $ids = array_merge($ids, $popular);
            }
        }

        $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $users = User::query()
            ->whereIn('id', $ids)
            ->when($term !== '', function ($query) use ($term, $op) {
                $like = '%' . addcslashes(ltrim($term, '@'), '%_\\') . '%';
                $query->where(function ($q) use ($like, $op) {
                    $q->where('name', $op, $like)->orWhere('username', $op, $like);
                });
            })
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'username', 'profile_photo_path', 'is_verified']);

        $myFollowing = $viewer ? $viewer->following()->pluck('users.id')->all() : [];
        $myFollowers = $viewer ? $viewer->followers()->pluck('users.id')->all() : [];

        $rows = $users->map(fn ($user) => [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'profile_photo_path' => $user->profile_photo_path,
            'is_verified' => (bool) $user->is_verified,
            'is_me' => $viewer && $viewer->id === $user->id,
            'is_following' => in_array($user->id, $myFollowing),
            'follows_me' => in_array($user->id, $myFollowers),
        ])->values()->all();

        return response()->json(['type' => $type, 'counts' => $counts, 'users' => $rows], 200);
    }
}
