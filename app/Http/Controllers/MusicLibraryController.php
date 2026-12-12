<?php

namespace App\Http\Controllers;

use App\Models\Artist;
use App\Models\MusicFavorite;
use App\Models\MusicGenre;
use App\Models\MusicTrack;
use App\Services\MusicAudioService;
use App\Services\MusicUsageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * REEM MUSIC : bibliothèque musicale sous licence.
 * Toutes les listes ne contiennent QUE des morceaux « playable » (licence valable, actif, territoire autorisé).
 */
class MusicLibraryController extends Controller
{
    private const CACHE_SECONDS = 300;

    public function __construct(private MusicAudioService $audio)
    {
    }

    // ------------------------------------------------------------------ présentation

    private function present(MusicTrack $t): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'artist_id' => $t->artist_id,
            'artist_name' => $t->artist?->name ?? '',
            'artist_verified' => (bool) ($t->artist?->is_verified),
            'album' => $t->album?->title,
            'genre' => $t->genre?->slug,
            'genre_name' => $t->genre?->name,
            'cover' => $t->cover_url ?? '',
            'duration' => (int) $t->duration_seconds,
            'usage_count' => (int) $t->usage_count,
            'play_count' => (int) $t->play_count,
            'released_at' => $t->released_at?->toDateString(),
            'is_favorite' => false,
        ];
    }

    private function base(Request $request): Builder
    {
        return MusicTrack::playable(MusicUsageService::country($request))
            ->with(['artist:id,name,is_verified', 'album:id,title', 'genre:id,name,slug']);
    }

    /** « like » ignorant la casse : ilike sur PostgreSQL (Neon), like sur MySQL */
    private function likeOp(): string
    {
        return \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }

    private function perPage(Request $request): int
    {
        return max(5, min((int) $request->query('per_page', 20), 40));
    }

    private function applyGenre(Request $request, Builder $query): Builder
    {
        $slug = (string) $request->query('genre', '');
        if ($slug !== '' && preg_match('/^[a-z0-9-]{1,40}$/', $slug)) {
            $query->whereHas('genre', fn ($g) => $g->where('slug', $slug));
        }
        return $query;
    }

    /** Pagine, met en cache (sans l'état « favori »), puis marque les favoris de l'utilisateur. */
    private function listing(Request $request, string $name, callable $build)
    {
        $country = MusicUsageService::country($request) ?? '-';
        $page = max(1, (int) $request->query('page', 1));
        $per = $this->perPage($request);
        $extra = md5(json_encode([$request->query('genre'), $request->query('q'), $request->query('artist_id')]));
        $key = "music:{$name}:{$country}:{$page}:{$per}:{$extra}";

        $payload = Cache::remember($key, self::CACHE_SECONDS, function () use ($build, $request, $per, $page) {
            $paginator = $build($this->base($request))->paginate($per, ['*'], 'page', $page);
            return [
                'data' => $paginator->getCollection()->map(fn ($t) => $this->present($t))->values()->all(),
                'meta' => [
                    'page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'has_more' => $paginator->hasMorePages(),
                ],
            ];
        });

        return response()->json($this->withFavorites($request, $payload));
    }

    private function withFavorites(Request $request, array $payload): array
    {
        $user = $request->user('sanctum');
        if (!$user || empty($payload['data'])) {
            return $payload;
        }
        $ids = array_column($payload['data'], 'id');
        $favs = MusicFavorite::where('user_id', $user->id)->whereIn('music_track_id', $ids)->pluck('music_track_id')->all();
        foreach ($payload['data'] as &$row) {
            $row['is_favorite'] = in_array($row['id'], $favs, true);
        }
        return $payload;
    }

    // ------------------------------------------------------------------ listes

    /** GET /music/trending : les plus utilisés ces 7 derniers jours */
    public function trending(Request $request)
    {
        return $this->listing($request, 'trending', fn (Builder $q) => $this->applyGenre($request, $q)
            ->withCount(['usages as recent_usage' => fn ($u) => $u->where('created_at', '>=', now()->subDays(7))])
            ->orderByDesc('recent_usage')->orderByDesc('usage_count')->orderByDesc('popularity')->orderByDesc('id'));
    }

    /** GET /music/popular */
    public function popular(Request $request)
    {
        return $this->listing($request, 'popular', fn (Builder $q) => $this->applyGenre($request, $q)
            ->orderByDesc('usage_count')->orderByDesc('play_count')->orderByDesc('popularity')->orderByDesc('id'));
    }

    /** GET /music/new-releases */
    public function newReleases(Request $request)
    {
        return $this->listing($request, 'new', fn (Builder $q) => $this->applyGenre($request, $q)
            ->orderByDesc('released_at')->orderByDesc('id'));
    }

    /** GET /music/for-you : les genres des favoris de l'utilisateur d'abord, sinon les tendances */
    public function forYou(Request $request)
    {
        $user = $request->user('sanctum');
        $genreIds = $user
            ? MusicFavorite::where('user_id', $user->id)->join('music_tracks', 'music_tracks.id', '=', 'music_favorites.music_track_id')
                ->whereNotNull('music_tracks.genre_id')->distinct()->pluck('music_tracks.genre_id')->all()
            : [];

        $build = function (Builder $q) use ($genreIds) {
            if ($genreIds) {
                $q->orderByRaw('CASE WHEN genre_id IN (' . implode(',', array_map('intval', $genreIds)) . ') THEN 0 ELSE 1 END');
            }
            return $q->orderByDesc('popularity')->orderByDesc('usage_count')->orderByDesc('id');
        };

        // Résultat personnel : pas de cache partagé entre utilisateurs
        $paginator = $build($this->base($request))->paginate($this->perPage($request));
        $payload = [
            'data' => $paginator->getCollection()->map(fn ($t) => $this->present($t))->values()->all(),
            'meta' => [
                'page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(),
                'total' => $paginator->total(), 'has_more' => $paginator->hasMorePages(),
            ],
        ];
        return response()->json($this->withFavorites($request, $payload));
    }

    /** GET /music/search?q= */
    public function search(Request $request)
    {
        $data = $request->validate([
            'q' => 'required|string|min:2|max:60',
            'page' => 'nullable|integer|min:1|max:200',
            'per_page' => 'nullable|integer|min:5|max:40',
            'genre' => 'nullable|string|max:40',
        ]);
        $like = '%' . addcslashes(trim($data['q']), '%_\\') . '%';

        // Recherche élargie : si peu de résultats chez nous, on cherche dans tout le catalogue libre Jamendo
        // (les morceaux trouvés sont importés avec leur licence, puis proposés comme les autres). Une fois par mot / 30 min.
        $term = mb_strtolower(trim($data['q']));
        if ((int) $request->query('page', 1) === 1 && Cache::add('music:ext:' . md5($term), 1, 1800)) {
            $localCount = $this->base($request)
                ->where(function ($w) use ($like) {
                    $op = $this->likeOp();
                    $w->where('music_tracks.title', $op, $like)
                        ->orWhereHas('artist', fn ($a) => $a->where('name', $op, $like));
                })->count();
            if ($localCount < 12) {
                app(\App\Services\JamendoCatalog::class)->searchAndImport($data['q'], 30);
            }
        }

        return $this->listing($request, 'search', fn (Builder $q) => $this->applyGenre($request, $q)
            ->where(function ($w) use ($like) {
                $op = $this->likeOp();
                $w->where('music_tracks.title', $op, $like)
                    ->orWhereHas('artist', fn ($a) => $a->where('name', $op, $like));
            })
            ->orderByDesc('usage_count')->orderByDesc('popularity')->orderByDesc('id'));
    }

    /** GET /music/genres */
    public function genres(Request $request)
    {
        $country = MusicUsageService::country($request) ?? '-';
        $rows = Cache::remember("music:genres:{$country}", 600, function () use ($request) {
            return MusicGenre::where('is_active', true)->orderBy('sort_order')
                ->withCount(['tracks as tracks_count' => fn ($t) => $t->playable(MusicUsageService::country($request))])
                ->get()
                ->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'slug' => $g->slug, 'tracks_count' => (int) $g->tracks_count])
                ->all();
        });
        return response()->json(['data' => $rows]);
    }

    // ------------------------------------------------------------------ artistes

    /** GET /music/artists */
    public function artists(Request $request)
    {
        $request->validate(['q' => 'nullable|string|max:60', 'per_page' => 'nullable|integer|min:5|max:40']);
        $country = MusicUsageService::country($request);
        $query = Artist::where('status', 'approved')
            ->whereHas('tracks', fn ($t) => $t->playable($country))
            ->withCount(['tracks as tracks_count' => fn ($t) => $t->playable($country)])
            ->orderByDesc('is_verified')->orderByDesc('tracks_count')->orderBy('name');
        if ($q = trim((string) $request->query('q', ''))) {
            $query->where('name', $this->likeOp(), '%' . addcslashes($q, '%_\\') . '%');
        }
        $p = $query->paginate($this->perPage($request));
        return response()->json([
            'data' => $p->getCollection()->map(fn ($a) => $this->presentArtist($a))->values(),
            'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'has_more' => $p->hasMorePages()],
        ]);
    }

    private function presentArtist(Artist $a): array
    {
        return [
            'id' => $a->id, 'name' => $a->name, 'slug' => $a->slug, 'bio' => $a->bio,
            'avatar' => $a->avatar_url, 'country' => $a->country, 'is_verified' => (bool) $a->is_verified,
            'tracks_count' => (int) ($a->tracks_count ?? 0),
        ];
    }

    /** GET /music/artists/{id} */
    public function artist(Request $request, int $id)
    {
        $country = MusicUsageService::country($request);
        $artist = Artist::where('status', 'approved')
            ->withCount(['tracks as tracks_count' => fn ($t) => $t->playable($country)])
            ->find($id);
        if (!$artist) {
            return response()->json(['message' => 'Artiste introuvable.'], 404);
        }
        $request->query->set('artist_id', (string) $id);
        $tracks = $this->base($request)->where('artist_id', $id)->orderByDesc('usage_count')->orderByDesc('id')->limit(50)->get();
        $payload = $this->withFavorites($request, ['data' => $tracks->map(fn ($t) => $this->present($t))->values()->all()]);

        return response()->json(['artist' => $this->presentArtist($artist), 'tracks' => $payload['data']]);
    }

    // ------------------------------------------------------------------ morceau

    /** GET /music/tracks/{id} : détail + forme d'onde + conditions de licence */
    public function track(Request $request, int $id)
    {
        $track = $this->base($request)->find($id);
        if (!$track) {
            return $this->gone();
        }
        $out = $this->present($track);
        $out['waveform'] = $this->audio->waveform($track);
        $out['max_clip_seconds'] = $track->maxClipSeconds();
        $out['clip_lengths'] = array_values(array_filter(
            (array) config('music.clip_lengths', [15, 30, 60]),
            fn ($s) => $track->duration_seconds <= 0 || $s <= $track->duration_seconds
        ));
        $license = $track->licenses()->where('status', 'active')->orderByDesc('id')->first();
        $out['license'] = $license ? [
            'type' => $license->type, 'licensor' => $license->licensor,
            'ends_at' => $license->ends_at?->toIso8601String(), 'restrictions' => $license->restrictions,
        ] : null;

        return response()->json($this->withFavorites($request, ['data' => [$out]])['data'][0]);
    }

    /** GET /music/tracks/{id}/preview : lien audio signé (expire ; le redemander s'il a expiré) */
    public function preview(Request $request, int $id)
    {
        $track = $this->base($request)->find($id);
        if (!$track) {
            return $this->gone();
        }
        // Un « écoute » par personne et par morceau toutes les 60 s
        $who = $request->user('sanctum')?->id ?? $request->ip();
        if (Cache::add("music:play:{$id}:{$who}", 1, 60)) {
            MusicTrack::whereKey($id)->increment('play_count');
        }
        [$url, $expires] = $this->audio->signedUrl($track);
        return response()->json(['url' => $url, 'expires_at' => $expires->toIso8601String()]);
    }

    /** GET /music/audio/{id} (lien signé) : le flux mp3, avec support « Range » pour ne pas tout télécharger */
    public function audio(Request $request, int $id)
    {
        $track = MusicTrack::playable(MusicUsageService::country($request))->find($id);
        if (!$track) {
            return $this->gone();
        }
        $file = $this->audio->ensureLocal($track);
        if (!$file) {
            return response()->json(['message' => 'Son momentanément indisponible.'], 502);
        }
        return response()->file($file, [
            'Content-Type' => 'audio/mpeg',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=3600',
            // Le lien est déjà signé : on autorise le navigateur (site web) à télécharger le fichier
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Expose-Headers' => 'Content-Length, Content-Range, Accept-Ranges',
        ]);
    }

    private function gone()
    {
        return response()->json(['message' => "Ce son n'est plus disponible."], 410);
    }

    // ------------------------------------------------------------------ favoris (connecté)

    /** GET /music/favorites */
    public function favorites(Request $request)
    {
        $ids = MusicFavorite::where('user_id', $request->user()->id)->orderByDesc('id')->pluck('music_track_id');
        $p = $this->base($request)->whereIn('music_tracks.id', $ids)->get()
            ->sortBy(fn ($t) => array_search($t->id, $ids->all(), true))->values();
        $data = $p->map(function ($t) {
            $row = $this->present($t);
            $row['is_favorite'] = true;
            return $row;
        })->all();
        return response()->json(['data' => $data, 'meta' => ['total' => count($data), 'has_more' => false]]);
    }

    /** POST /music/favorites {music_track_id} */
    public function addFavorite(Request $request)
    {
        $data = $request->validate(['music_track_id' => 'required|integer']);
        if (!$this->base($request)->whereKey($data['music_track_id'])->exists()) {
            return $this->gone();
        }
        MusicFavorite::firstOrCreate(['user_id' => $request->user()->id, 'music_track_id' => $data['music_track_id']]);
        return response()->json(['message' => 'Ajouté aux favoris.', 'is_favorite' => true], 201);
    }

    /** DELETE /music/favorites/{id}  (id = identifiant du morceau) */
    public function removeFavorite(Request $request, int $id)
    {
        MusicFavorite::where('user_id', $request->user()->id)->where('music_track_id', $id)->delete();
        return response()->json(['message' => 'Retiré des favoris.', 'is_favorite' => false]);
    }
}
