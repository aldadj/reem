<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AnnotatesVideos;
use App\Models\User;
use App\Models\Video;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    use AnnotatesVideos;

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
            $result['videos'] = $this->searchVideos($term, $viewer, $type === 'top' ? 12 : 40);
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

        return User::query()
            ->when($viewer, fn ($query) => $query->where('id', '!=', $viewer->id))
            ->where(function ($query) use ($like) {
                $query->where('name', 'like', $like)->orWhere('username', 'like', $like);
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
            ])
            ->values()
            ->all();
    }

    private function searchVideos(string $term, $viewer, int $limit)
    {
        $like = $this->like($term);

        $videos = $this->publicOnly(
            Video::with('user')->withCount(['likes', 'comments']),
            $viewer
        )
            ->where(function ($query) use ($like) {
                $query->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like));
            })
            ->orderByDesc('likes_count')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        $this->annotateFollowState($videos, $viewer);

        return $videos;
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
                $text->where('title', 'like', $like)->orWhere('description', 'like', $like);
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
