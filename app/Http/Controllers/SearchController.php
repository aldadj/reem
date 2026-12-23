<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Video;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SearchController extends Controller
{
    // GET /search?q=...&type=top|users|videos|hashtags
    public function index(Request $request)
    {
        $term = trim((string) $request->query('q', ''));
        $type = (string) $request->query('type', 'top');
        $viewer = $request->user('sanctum');

        $result = ['users' => [], 'videos' => [], 'hashtags' => []];

        if (mb_strlen(ltrim($term, '#')) < 1) {
            return response()->json($result, 200);
        }

        if (in_array($type, ['top', 'users'], true)) {
            $result['users'] = $this->searchUsers($term, $viewer, $type === 'top' ? 5 : 30);
        }
        if (in_array($type, ['top', 'videos'], true)) {
            $result['videos'] = $this->searchVideos($term, $viewer, $type === 'top' ? 12 : 24);
        }
        if (in_array($type, ['top', 'hashtags'], true)) {
            $result['hashtags'] = $this->collectHashtags(ltrim($term, '#'), $type === 'top' ? 5 : 30);
        }

        return response()->json($result, 200);
    }

    // GET /search/suggestions : hashtags du moment (calculés sur les vidéos récentes)
    public function suggestions()
    {
        return response()->json([
            'hashtags' => $this->collectHashtags('', 10, 30),
        ], 200);
    }

    // Neon / PostgreSQL : « like » tient compte des majuscules, pas « ilike »
    private function op(): string
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }

    private function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    private function publicOnly($query, $viewer)
    {
        return $query->where(function ($visibility) use ($viewer) {
            $visibility->whereNull('visibility')->orWhere('visibility', 'public');
            if ($viewer) {
                $visibility->orWhere('user_id', $viewer->id);
            }
        });
    }

    private function searchUsers(string $term, $viewer, int $limit): array
    {
        $like = $this->like(ltrim($term, '@#'));
        $followingIds = $viewer ? $viewer->following()->pluck('users.id')->all() : [];
        $followerIds = $viewer ? $viewer->followers()->pluck('users.id')->all() : [];

        return User::query()
            ->when($viewer, fn ($query) => $query->where('id', '!=', $viewer->id))
            ->where(function ($query) use ($like) {
                $op = $this->op();
                $query->where('name', $op, $like)
                    ->orWhere('username', $op, $like)
                    ->orWhere('bio', $op, $like);
            })
            ->withCount('followers')
            ->orderByDesc('followers_count')
            ->limit($limit)
            ->get(['id', 'name', 'username', 'profile_photo_path', 'bio'])
            ->map(fn ($user) => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'profile_photo_path' => $user->profile_photo_path,
                'bio' => $user->bio,
                'followers_count' => $user->followers_count,
                'is_following' => in_array($user->id, $followingIds),
                'follows_me' => in_array($user->id, $followerIds),
            ])
            ->values()
            ->all();
    }

    // Cherche dans tout ce qui a été écrit à la publication : titre, description (hashtags compris),
    // musique, nom et pseudo du créateur, et les commentaires. Chaque mot tapé doit se retrouver quelque part.
    private function searchVideos(string $term, $viewer, int $limit)
    {
        $op = $this->op();
        $words = preg_split('/\s+/u', trim(ltrim($term, '#@')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_slice($words, 0, 5);

        $query = $this->publicOnly(
            Video::with('user:id,name,username,profile_photo_path,is_verified'),
            $viewer
        );

        foreach ($words as $word) {
            $like = $this->like($word);
            $query->where(function ($q) use ($like, $op) {
                $q->where('title', $op, $like)
                    ->orWhere('description', $op, $like)
                    ->orWhere('music_title', $op, $like)
                    ->orWhere('music_artist', $op, $like)
                    ->orWhereHas('user', fn ($user) => $user
                        ->where('name', $op, $like)
                        ->orWhere('username', $op, $like))
                    ->orWhereHas('comments', fn ($comment) => $comment->where('comment', $op, $like));
            });
        }

        return $query->orderByDesc('created_at')->limit($limit)->get();
    }

    // Hashtags lus dans les titres et descriptions des vidéos publiques récentes
    private function collectHashtags(string $needle, int $limit, ?int $days = null): array
    {
        $query = Video::query()
            ->where(function ($visibility) {
                $visibility->whereNull('visibility')->orWhere('visibility', 'public');
            })
            ->where(function ($text) {
                $text->where('title', 'like', '%#%')->orWhere('description', 'like', '%#%');
            })
            ->latest()
            ->limit(600);

        if ($needle !== '') {
            $like = '%#' . addcslashes($needle, '%_\\') . '%';
            $query->where(function ($text) use ($like) {
                $text->where('title', $this->op(), $like)->orWhere('description', $this->op(), $like);
            });
        }
        if ($days) {
            $query->where('created_at', '>=', now()->subDays($days));
        }

        $counts = [];
        foreach ($query->get(['title', 'description']) as $video) {
            preg_match_all('/#([\p{L}\p{N}_]+)/u', ($video->title ?? '') . ' ' . ($video->description ?? ''), $matches);
            foreach (array_unique(array_map('mb_strtolower', $matches[1])) as $tag) {
                if ($needle !== '' && !str_contains($tag, mb_strtolower($needle))) {
                    continue;
                }
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }

        arsort($counts);

        $out = [];
        foreach (array_slice($counts, 0, $limit, true) as $tag => $count) {
            $out[] = ['tag' => (string) $tag, 'videos_count' => $count];
        }

        return $out;
    }
}
