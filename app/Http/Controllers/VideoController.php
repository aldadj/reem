<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AnnotatesVideos;
use App\Models\Video;
use App\Models\VideoView;
use App\Models\Repost;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use App\Models\UserNotification;
use Illuminate\Http\Request;
use App\Services\PointService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Cloudinary\Cloudinary;
use Illuminate\Support\Facades\DB;

class VideoController extends Controller
{
    use AnnotatesVideos;

    // Récupérer le flux de vidéos
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $viewer = $request->user('sanctum');

        $query = Video::with('user')
            ->withCount(['likes', 'comments', 'reposts'])
            // Les vidéos privées / réservées aux amis n'apparaissent pas dans le fil public
            ->where(function ($visibility) use ($viewer) {
                $visibility->whereNull('visibility')->orWhere('visibility', 'public');
                if ($viewer) {
                    $visibility->orWhere('user_id', $viewer->id);
                }
            });

        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery->where('name', 'like', "%{$search}%");
                    });
            })->orderByDesc('created_at');
        } elseif ($request->query('order') === 'recent') {
            // Communauté : les plus récentes d'abord
            $query->orderByDesc('created_at');
        } else {
            $query->inRandomOrder();
        }

        if ($request->user('sanctum')) {
            $query->withExists(['likes as liked_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user('sanctum')->id);
            }]);
            $query->withExists(['favorites as favorited_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user('sanctum')->id);
            }]);
        }

        $defaultPerPage = $search !== '' ? 20 : 5;
        $perPage = max(1, min((int) $request->query('per_page', $defaultPerPage), 50));
        $videos = $query->paginate($perPage);

        $this->annotateFollowState($videos, $request->user('sanctum'));

        return response()->json($videos, 200);
    }

    /**
     * « Pour toi » : un fil classé par pertinence, avec pagination stable.
     *  - les nouveautés (moins de 72 h, pas encore vues) passent d'abord, dans un ordre mélangé ;
     *  - les autres vidéos non vues s'intercalent (1 sur 4) ; les vidéos déjà vues viennent à la fin ;
     *  - un « seed » donne un mélange différent à chaque ouverture, identique d'une page à l'autre.
     * GET /videos/for-you?page=1&per_page=10&seed=abc123
     */
    public function forYou(Request $request)
    {
        $viewer = $request->user('sanctum');
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min((int) $request->query('per_page', 10), 30));
        $seed = substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->query('seed', '0')), 0, 32);

        $candidatesQuery = Video::query()
            ->where(function ($visibility) {
                $visibility->whereNull('visibility')->orWhere('visibility', 'public');
            })
            ->select('id', 'user_id', 'views_count', 'created_at', 'description')
            ->withCount(['likes', 'comments', 'reposts'])
            ->orderByDesc('created_at')
            ->limit(500);

        $seenIds = [];
        if ($viewer) {
            $candidatesQuery->where('user_id', '!=', $viewer->id);
            // « Pas intéressé » / « Ne plus voir ce créateur »
            $hidden = \Illuminate\Support\Facades\DB::table('feed_hides')->where('user_id', $viewer->id)->get(['kind', 'target_id']);
            $hiddenVideos = $hidden->where('kind', 'video')->pluck('target_id')->all();
            $hiddenCreators = $hidden->where('kind', 'creator')->pluck('target_id')->all();
            if ($hiddenVideos) {
                $candidatesQuery->whereNotIn('id', $hiddenVideos);
            }
            if ($hiddenCreators) {
                $candidatesQuery->whereNotIn('user_id', $hiddenCreators);
            }
            $seenIds = array_flip(VideoView::where('user_id', $viewer->id)->pluck('video_id')->all());
        }

        // Trois groupes :
        //  A = nouveautés (moins de 72 h) pas encore vues  -> toujours en premier, mélangées entre elles
        //  B = autres vidéos pas encore vues               -> mélangées, un peu favorisées par l'engagement
        //  C = déjà vues                                   -> à la fin
        // B s'intercale dans A (1 vidéo sur 4) pour que le fil ne ressemble jamais à une liste par date.
        $now = time();
        $groupA = [];
        $groupB = [];
        $groupC = [];
        $candidates = $candidatesQuery->get();
        $stats = \App\Services\FeedRanker::stats($candidates->pluck('id')->all());
        $profile = \App\Services\FeedRanker::profile($viewer?->id);
        foreach ($candidates as $c) {
            $jitter = (crc32($seed . ':' . $c->id) % 10000) / 10000; // 0..1, fixe pour un seed donné
            $ageHours = max(0, ($now - $c->created_at->getTimestamp()) / 3600);
            $engagement = $c->likes_count * 3 + $c->comments_count * 4 + $c->reposts_count * 5 + log(1 + (int) $c->views_count);

            // Qualité mesurée (temps regardé, engagement, abandons) + test auprès d'un petit groupe + goûts du spectateur
            $s = $stats[$c->id] ?? null;
            $quality = \App\Services\FeedRanker::quality($s, (int) $c->likes_count, (int) $c->comments_count, (int) $c->reposts_count);
            $boost = \App\Services\FeedRanker::boost($s, $quality);
            $personal = \App\Services\FeedRanker::personal($profile, (int) $c->user_id, (string) $c->description);
            $viral = $quality !== null && $quality >= \App\Services\FeedRanker::VIRAL_QUALITY;

            if (isset($seenIds[$c->id])) {
                $groupC[$c->id] = $jitter + 0.2 * log(1 + $engagement) + 0.5 * $personal;
            } elseif ($ageHours < 72 || $viral) {
                // nouveautés ET vidéos qui marchent : hasard + récence + qualité + goûts
                $groupA[$c->id] = $jitter + 0.35 * exp(-$ageHours / 24) + $boost + $personal;
            } else {
                $groupB[$c->id] = $jitter * 1.4 + 0.12 * log(1 + $engagement) + $boost + $personal;
            }
        }
        arsort($groupA);
        arsort($groupB);
        arsort($groupC);

        $a = array_keys($groupA);
        $b = array_keys($groupB);
        $orderedIds = [];
        $ia = 0;
        $ib = 0;
        while ($ia < count($a) || $ib < count($b)) {
            for ($k = 0; $k < 3 && $ia < count($a); $k++) {
                $orderedIds[] = $a[$ia++];
            }
            if ($ib < count($b)) {
                $orderedIds[] = $b[$ib++];
            } elseif ($ia >= count($a)) {
                break;
            }
        }
        $orderedIds = array_merge($orderedIds, array_keys($groupC));
        $total = count($orderedIds);
        $pageIds = array_slice($orderedIds, ($page - 1) * $perPage, $perPage);

        $videos = collect();
        if ($pageIds) {
            $query = Video::with('user')
                ->withCount(['likes', 'comments', 'reposts'])
                ->whereIn('id', $pageIds);
            if ($viewer) {
                $query->withExists(['likes as liked_by_user' => function ($q) use ($viewer) {
                    $q->where('user_id', $viewer->id);
                }]);
                $query->withExists(['favorites as favorited_by_user' => function ($q) use ($viewer) {
                    $q->where('user_id', $viewer->id);
                }]);
            }
            $byId = $query->get()->keyBy('id');
            $videos = collect($pageIds)->map(fn ($id) => $byId->get($id))->filter()->values();
        }

        $this->annotateFollowState($videos, $viewer);

        $paginator = new LengthAwarePaginator($videos, $total, $perPage, $page);

        return response()->json($paginator, 200);
    }

    /**
     * Compte une vue. Un utilisateur connecté = une seule vue par vidéo ;
     * un visiteur = une vue par heure et par adresse IP.
     * POST /videos/{id}/view
     */
    public function recordView(Request $request, int $id)
    {
        $viewer = $request->user('sanctum');
        $video = Video::find($id);
        if (!$video) {
            return response()->json(['message' => 'Vidéo introuvable'], 404);
        }
        if (!in_array($video->visibility, [null, 'public'], true) && (!$viewer || $viewer->id !== $video->user_id)) {
            return response()->json(['message' => 'Vidéo introuvable'], 404);
        }

        // Règle unique de comptage (voir App\Services\ViewPolicy) : une vue par utilisateur et par vidéo ;
        // visiteur anonyme : une par appareil/IP et par heure. L'appel arrive après 2 s de lecture réelle.
        $device = (string) $request->input('device_id', '');
        \App\Services\ViewPolicy::count($video, $viewer?->id, $device !== '' ? substr($device, 0, 64) : (string) $request->ip());

        return response()->json(['views_count' => (int) DB::table('videos')->where('id', $video->id)->value('views_count')], 200);
    }

    /**
     * Repost : on repartage une vidéo (une seule fois). Rappeler la route annule le repost.
     * POST /videos/{id}/repost
     */
    public function toggleRepost(Request $request, int $id)
    {
        $user = $request->user();
        $video = Video::find($id);
        if (!$video || !in_array($video->visibility, [null, 'public'], true)) {
            return response()->json(['message' => 'Vidéo introuvable'], 404);
        }
        if ($video->user_id === $user->id) {
            return response()->json(['message' => 'Tu ne peux pas reposter ta propre vidéo.'], 422);
        }

        $existing = Repost::where('video_id', $video->id)->where('user_id', $user->id)->first();
        if ($existing) {
            $existing->delete();
            $reposted = false;
            UserNotification::where('user_id', $video->user_id)
                ->where('actor_id', $user->id)
                ->where('type', 'repost')
                ->where('subject_id', $video->id)
                ->delete();
        } else {
            Repost::create(['video_id' => $video->id, 'user_id' => $user->id]);
            $reposted = true;

            UserNotification::create([
                'user_id' => $video->user_id,
                'actor_id' => $user->id,
                'type' => 'repost',
                'subject_type' => 'video',
                'subject_id' => $video->id,
                'message' => "{$user->name} a repartagé votre vidéo.",
                'data' => json_encode(['video_id' => $video->id]),
            ]);
        }

        return response()->json([
            'reposted' => $reposted,
            'reposts_count' => Repost::where('video_id', $video->id)->count(),
        ], 200);
    }

    public function friends(Request $request)
    {
        if (!$request->user()) {
            return response()->json(['message' => 'Non authentifié'], 401);
        }

        // Amis : les personnes que je suis ET qui me suivent aussi
        $followingIds = $request->user()->following()->pluck('users.id');
        $followerIds = $request->user()->followers()->pluck('users.id');
        $friendIds = $followingIds->intersect($followerIds)->values();

        $query = Video::with('user')
            ->withCount(['likes', 'comments', 'reposts'])
            ->whereIn('user_id', $friendIds)
            ->where(function ($query) {
                $query->where('visibility', 'public')->orWhere('visibility', 'friends');
            })
            ->orderByDesc('created_at');

        $query->withExists(['likes as liked_by_user' => function ($query) use ($request) {
            $query->where('user_id', $request->user()->id);
        }]);
        $query->withExists(['favorites as favorited_by_user' => function ($query) use ($request) {
            $query->where('user_id', $request->user()->id);
        }]);

        $videos = $query->paginate(30);

        $this->annotateFollowState($videos, $request->user());

        return response()->json($videos, 200);
    }

    // Suivis : uniquement les vidéos des personnes que je suis
    public function following(Request $request)
    {
        $user = $request->user();

        $followingIds = $user->following()->pluck('users.id');
        $friendIds = $followingIds->intersect($user->followers()->pluck('users.id'))->values();

        // Suivis = toutes les personnes que je suis, qu'elles me suivent en retour ou non.
        // Les vidéos « amis » ne sont visibles que si le suivi est réciproque.
        $query = Video::with('user')
            ->withCount(['likes', 'comments', 'reposts'])
            ->whereIn('user_id', $followingIds)
            ->where(function ($visibility) use ($friendIds) {
                $visibility->whereNull('visibility')->orWhere('visibility', 'public')
                    ->orWhere(fn ($q) => $q->where('visibility', 'friends')->whereIn('user_id', $friendIds));
            })
            ->orderByDesc('created_at');

        $query->withExists(['likes as liked_by_user' => function ($query) use ($user) {
            $query->where('user_id', $user->id);
        }]);
        $query->withExists(['favorites as favorited_by_user' => function ($query) use ($user) {
            $query->where('user_id', $user->id);
        }]);

        $videos = $query->paginate(30);

        $this->annotateFollowState($videos, $user);

        return response()->json($videos, 200);
    }


    /**
     * POST /videos/upload-url : adresse signée pour envoyer un fichier directement à Backblaze.
     * Corps : kind = video | thumbnail, ext = mp4, mov, jpg…
     */
    public function uploadUrl(Request $request)
    {
        if (!\App\Services\MediaStore::enabled()) {
            return response()->json(['message' => 'Envoi direct indisponible.'], 400);
        }
        $data = $request->validate([
            'kind' => 'required|in:video,thumbnail',
            'ext' => 'required|string|in:mp4,mov,webm,mkv,avi,3gp,jpg,jpeg,png,webp',
        ]);
        $isVideo = $data['kind'] === 'video';
        $key = \App\Services\MediaStore::newKey($isVideo ? 'reem/videos' : 'reem/thumbnails', (int) $request->user()->id, $data['ext']);

        return response()->json([
            'upload_url' => \App\Services\MediaStore::presignPut($key, 3600),
            'key' => $key,
            'content_type' => \App\Services\MediaStore::mime($data['ext']),
        ]);
    }

    // Upload d'une vidéo
    public function store(Request $request)
    {
        try {
            if (!$request->user()) {
                return response()->json(['message' => 'Connexion requise pour publier une vidéo.'], 401);
            }

            $validatedData = $request->validate([
                'video_key' => 'nullable|string|max:200',
                'thumbnail_key' => 'nullable|string|max:200',
                'video' => 'required_without:video_key|nullable|file|mimes:mp4,mov,avi,mkv,webm|mimetypes:video/mp4,video/quicktime,video/x-msvideo,video/x-matroska,video/webm,application/octet-stream|max:102400',
                'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
                'title' => 'nullable|string|max:255',
                'description' => 'nullable|string|max:2000',
                'caption' => 'nullable|string|max:2000',
                'visibility' => 'nullable|string|in:public,friends,private',
                // Découpe demandée par le client web/ordinateur (en secondes)
                'trim_start' => 'nullable|numeric|min:0',
                'trim_end' => 'nullable|numeric|gt:trim_start',
                // Filtre demandé par le client web/ordinateur
                'filter' => 'nullable|string|in:none,vintage,gray,sepia,cold,warm',
            ]);

            // REEM MUSIC : on vérifie la licence AVANT d'envoyer la vidéo (un son retiré bloque la publication)
            $musicService = app(\App\Services\MusicUsageService::class);
            $music = $musicService->validateForPublish($request);

            $caption = $request->input('caption', $request->input('description', $request->input('title')));
            $title = $request->input('title');
            $description = $request->input('description');
            $visibility = $request->input('visibility', 'public');

            $videoKey = null; // clé Backblaze de la vidéo (pour la conversion H.264 après la réponse)
            if ($request->filled('video_key') || ($request->hasFile('video') && $request->file('video')->isValid())) {
                if ($request->filled('video_key')) {
                    // Envoi direct depuis l'application vers Backblaze : on vérifie seulement le fichier
                    if (!\App\Services\MediaStore::enabled()) {
                        return response()->json(['message' => 'Envoi direct indisponible.'], 400);
                    }
                    $uid = (int) $request->user()->id;
                    $vKey = (string) $request->input('video_key');
                    if (!str_starts_with($vKey, 'reem/videos/' . $uid . '/') || str_contains($vKey, '..') || !\App\Services\MediaStore::exists($vKey)) {
                        return response()->json(['message' => 'Vidéo introuvable : réessaie l\'envoi.'], 422);
                    }
                    $videoUrl = \App\Services\MediaStore::publicUrl($vKey);
                    $videoKey = $vKey;
                    $thumbnailUrl = null;
                    $tKey = (string) $request->input('thumbnail_key', '');
                    if ($tKey !== '' && str_starts_with($tKey, 'reem/thumbnails/' . $uid . '/') && !str_contains($tKey, '..')) {
                        $thumbnailUrl = \App\Services\MediaStore::publicUrl($tKey);
                    }
                } elseif (\App\Services\MediaStore::enabled()) {
                    // Stockage Backblaze B2 : découpe, filtre et miniature faits ici avec ffmpeg
                    $videoFile = $request->file('video');
                    $up = \App\Services\MediaStore::uploadVideo(
                        $videoFile->getRealPath(),
                        'reem/videos',
                        $videoFile->getClientOriginalExtension() ?: 'mp4',
                        [
                            'trim_start' => $request->filled('trim_end') ? (float) $request->input('trim_start', 0) : null,
                            'trim_end' => $request->filled('trim_end') ? (float) $request->input('trim_end') : null,
                            'filter' => $request->input('filter'),
                            'thumbnail' => $request->file('thumbnail') ? $request->file('thumbnail')->getRealPath() : null,
                        ]
                    );
                    $videoUrl = $up['url'];
                    $videoKey = $up['key'] ?? null;
                    $thumbnailUrl = $up['thumbnail'];
                } else {
                    $cloudinary = new Cloudinary();

    $uploadOptions = [
        'resource_type' => 'video',
        'folder' => 'reem/videos',
        // Aucune transformation préparée à l'envoi : le plan gratuit Cloudinary est limité en crédits.
    ];

    // Découpe côté serveur (web/ordinateur) : Cloudinary ne garde que la partie choisie
    if ($request->filled('trim_end')) {
        $uploadOptions['transformation'] = [[
            'start_offset' => round((float) $request->input('trim_start', 0), 2),
            'end_offset' => round((float) $request->input('trim_end'), 2),
        ]];
    }

    $uploadResult = $cloudinary->uploadApi()->upload(
        $request->file('video')->getRealPath(),
        $uploadOptions
    );

    $videoUrl = $uploadResult['secure_url'];

    // Filtre (web/ordinateur) : transformation Cloudinary appliquée à la lecture de la vidéo
    $filterTransformations = [
        'vintage' => 'e_sepia:60/e_vignette:30',
        'gray'    => 'e_grayscale',
        'sepia'   => 'e_sepia:80',
        'cold'    => 'e_colorize:25,co_rgb:3b82f6',
        'warm'    => 'e_colorize:25,co_rgb:f97316',
    ];
    $selectedFilter = $request->input('filter');
    if ($selectedFilter && isset($filterTransformations[$selectedFilter])) {
        $videoUrl = str_replace(
            '/video/upload/',
            '/video/upload/' . $filterTransformations[$selectedFilter] . '/',
            $videoUrl
        );
    }
                    $thumbnailUrl = preg_replace(
                        '/\/video\/upload\//',
                        '/video/upload/so_0,w_720,h_1280,c_fill,q_auto/',
                        $videoUrl
                    );
                    $thumbnailUrl = preg_replace('/\.(mp4|mov|avi|mkv|webm)$/i', '.jpg', $thumbnailUrl);

                    if ($request->file('thumbnail')) {
                        $thumbnailResult = $cloudinary->uploadApi()->upload(
                            $request->file('thumbnail')->getRealPath(),
                            ['resource_type' => 'image', 'folder' => 'reem/thumbnails']
                        );
                        $thumbnailUrl = $thumbnailResult['secure_url'];
                    }

                }

                $videoTitle = $title ?: $caption ?: ($validatedData['description'] ?? 'Vidéo sans titre');
                $videoDescription = $description ?: $caption ?: ($validatedData['description'] ?? null);

                $video = Video::create([
                    'user_id' => $request->user()->id,
                    'title' => substr($videoTitle, 0, 255),
                    'description' => $videoDescription,
                    'video_path' => $videoUrl,
                    'thumbnail_path' => $thumbnailUrl,
                    'visibility' => $visibility,
                    'is_draft' => $request->boolean('is_draft'),
                ] + ($music ? $musicService->videoFields($music) : []));
            if (!$request->boolean('is_draft') && in_array($visibility, ['public', null], true)) {
                \App\Services\FollowerNotifier::send($request->user(), 'new_video', 'video', $video->id, "{$request->user()->name} a publié une nouvelle vidéo", 3);
            }

            // Brouillon retravaillé : la nouvelle version remplace l’ancienne
            if ($request->filled('replace_draft_id')) {
                Video::withoutGlobalScope('published')->where('user_id', $request->user()->id)
                    ->where('is_draft', true)->whereKey((int) $request->input('replace_draft_id'))->delete();
            }

                if ($music) {
                    try {
                        $musicService->record($video, $music, $request->user()->id);
                    } catch (\Throwable $e) {
                        Log::warning('Music usage record failed: ' . $e->getMessage());
                    }
                }

                try {
                    if (!$request->boolean('is_draft')) {
                        app(PointService::class)->addPoints($request->user(), PointService::ACTION_PUBLISH, "Publication de : " . ($video->title ?: 'nouvelle vidéo'));
                    }
                } catch (\Throwable $e) {
                    Log::warning('Video publish points failed: ' . $e->getMessage());
                }

                $response = response()->json([
                    'message' => 'Vidéo publiée avec succès !',
                    'video' => $video
                ], 201);

                // Compatibilité : conversion en H.264 si besoin, APRÈS l'envoi de la réponse (la publication n'attend pas)
                if ($videoKey && \App\Services\MediaStore::enabled()) {
                    $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
                    $response->headers->set('Connection', 'close');
                    dispatch(function () use ($videoKey) {
                        \App\Services\MediaStore::normalizeToH264($videoKey);
                    })->afterResponse();
                }

                return $response;
            }

            return response()->json(['message' => 'Fichier vidéo introuvable'], 400);
        } catch (ValidationException $e) {
            // Spécifiquement pour les erreurs de validation, pour un message clair.
            return response()->json([
                'message' => 'Échec de la publication : ' . $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            // Pour toutes les autres erreurs (ex: FFmpeg, disque plein, etc.)
            Log::error('Échec de la publication de la vidéo.', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);


            return response()->json([
                'message' => 'Erreur serveur: ' . $e->getMessage(),
            ], 500);
        }
    }

    
    public function toggleLike(Request $request, int $id)
    {
        $user = $request->user();
    
        $result = DB::transaction(function () use ($id, $user) {
            // Verrouille la vidéo pendant le traitement du like.
            $video = Video::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();
    
            $existingLike = $video->likes()
                ->where('user_id', $user->id)
                ->first();
    
            if ($existingLike) {
                $existingLike->delete();
                $liked = false;
    
                UserNotification::where('user_id', $video->user_id)
                    ->where('actor_id', $user->id)
                    ->where('type', 'like')
                    ->where('subject_type', 'video')
                    ->where('subject_id', $video->id)
                    ->delete();
            } else {
                $video->likes()->create([
                    'user_id' => $user->id,
                ]);
    
                $liked = true;
    
                if ($video->user_id !== $user->id) {
                    UserNotification::create([
                        'user_id' => $video->user_id,
                        'actor_id' => $user->id,
                        'type' => 'like',
                        'subject_type' => 'video',
                        'subject_id' => $video->id,
                        'message' => "{$user->name} a aimé votre vidéo.",
                        'data' => json_encode([
                            'video_id' => $video->id,
                        ]),
                    ]);
                }
            }
    
            return [
                'liked' => $liked,
                'likes_count' => $video->likes()->count(),
                'video' => $video,
            ];
        });
    
        // Attribution des points uniquement après validation de la transaction.
        if ($result['liked'] && $result['video']->user_id !== $user->id) {
            try {
                app(PointService::class)->addPoints(
                    $result['video']->user,
                    PointService::ACTION_LIKE_RECEIVED,
                    "Interaction reçue sur : {$result['video']->title}"
                );
            } catch (\Throwable $e) {
                Log::warning('Like points failed: ' . $e->getMessage());
            }
        }
    
        return response()->json([
            'liked' => $result['liked'],
            'likes_count' => $result['likes_count'],
        ], 200);
    }
    

    public function toggleFavorite(Request $request, int $id)
    {
        $video = Video::findOrFail($id);
        $user = $request->user();

        $existingFavorite = $video->favorites()->where('user_id', $user->id)->first();

        if ($existingFavorite) {
            $existingFavorite->delete();
            $favorited = false;
            UserNotification::where('user_id', $video->user_id)
                ->where('actor_id', $user->id)
                ->where('type', 'favorite')
                ->where('subject_type', 'video')
                ->where('subject_id', $video->id)
                ->delete();
        } else {
            $video->favorites()->create([
                'user_id' => $user->id,
            ]);
            $favorited = true;

            if ($video->user_id !== $user->id) {
                UserNotification::create([
                    'user_id' => $video->user_id,
                    'actor_id' => $user->id,
                    'type' => 'favorite',
                    'subject_type' => 'video',
                    'subject_id' => $video->id,
                    'message' => "{$user->name} a ajouté votre vidéo aux favoris.",
                    'data' => json_encode(['video_id' => $video->id]),
                ]);
            }
        }

        return response()->json([
            'favorited' => $favorited,
        ], 200);
    }

    public function userVideos(Request $request)
    {
        $query = Video::withCount(['likes', 'comments'])
            ->where('user_id', $request->user()->id)
            ->orderByRaw('pinned_at IS NULL')
            ->orderByDesc('pinned_at')
            ->orderByDesc('created_at');

        if ($request->user()) {
            $query->withExists(['likes as liked_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            }]);
            $query->withExists(['favorites as favorited_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            }]);
        }

        $videos = $query->get();

        $this->annotateFollowState($videos, $request->user());

        return response()->json($videos, 200);
    }

    public function userLikedVideos(Request $request)
    {
        $query = Video::withCount(['likes', 'comments'])
            ->whereHas('likes', function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            })
            ->orderByDesc('created_at');

        if ($request->user()) {
            $query->withExists(['likes as liked_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            }]);
            $query->withExists(['favorites as favorited_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user()->id);
            }]);
        }

        $videos = $query->get();

        $this->annotateFollowState($videos, $request->user());

        return response()->json($videos, 200);
    }

    // Mes favoris (privés)
    public function userFavoriteVideos(Request $request)
    {
        $me = $request->user();
        $query = Video::withCount(['likes', 'comments'])
            ->whereHas('favorites', fn ($q) => $q->where('user_id', $me->id))
            ->where(function ($visibility) use ($me) {
                $visibility->whereNull('visibility')->orWhere('visibility', 'public')->orWhere('user_id', $me->id);
            })
            ->with('user:id,name,username,profile_photo_path,is_verified')
            ->orderByDesc('created_at');

        $query->withExists(['likes as liked_by_user' => fn ($q) => $q->where('user_id', $me->id)]);
        $query->withExists(['favorites as favorited_by_user' => fn ($q) => $q->where('user_id', $me->id)]);

        $videos = $query->get();
        $this->annotateFollowState($videos, $me);

        return response()->json($videos, 200);
    }

    // Vidéos repartagées par une personne (visibles par tous, vidéos publiques seulement)
    public function repostedVideosById(Request $request, int $id)
    {
        $viewer = $request->user('sanctum');
        $query = Video::withCount(['likes', 'comments'])
            ->whereHas('reposts', fn ($q) => $q->where('user_id', $id))
            ->where(function ($visibility) {
                $visibility->whereNull('visibility')->orWhere('visibility', 'public');
            })
            ->with('user:id,name,username,profile_photo_path,is_verified')
            ->orderByDesc('created_at');

        if ($viewer) {
            $query->withExists(['likes as liked_by_user' => fn ($q) => $q->where('user_id', $viewer->id)]);
            $query->withExists(['favorites as favorited_by_user' => fn ($q) => $q->where('user_id', $viewer->id)]);
        }

        $videos = $query->get();
        $this->annotateFollowState($videos, $viewer);

        return response()->json($videos, 200);
    }

    public function userVideosById(Request $request, int $id)
    {
        $viewer = $request->user('sanctum');

        $query = Video::withCount(['likes', 'comments'])
            ->where('user_id', $id)
            ->where(function ($visibility) use ($viewer, $id) {
                $visibility->whereNull('visibility')->orWhere('visibility', 'public');

                if ($viewer && $viewer->id === $id) {
                    // Sur son propre profil, on voit tout
                    $visibility->orWhereIn('visibility', ['friends', 'private']);
                } elseif ($viewer) {
                    // Les amis (abonnement réciproque) voient aussi les vidéos « amis »
                    $isFriend = $viewer->following()->where('users.id', $id)->exists()
                        && $viewer->followers()->where('users.id', $id)->exists();
                    if ($isFriend) {
                        $visibility->orWhere('visibility', 'friends');
                    }
                }
            })
            ->orderByRaw('pinned_at IS NULL')
            ->orderByDesc('pinned_at')
            ->orderByDesc('created_at');

        if ($request->user('sanctum')) {
            $query->withExists(['likes as liked_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user('sanctum')->id);
            }]);
            $query->withExists(['favorites as favorited_by_user' => function ($query) use ($request) {
                $query->where('user_id', $request->user('sanctum')->id);
            }]);
        }

        $videos = $query->get();

        $this->annotateFollowState($videos, $request->user('sanctum'));

        return response()->json($videos, 200);
    }
    // Une vidéo précise (ouverte depuis une notification)
    public function show(Request $request, int $id)
    {
        $user = $request->user('sanctum');

        $query = Video::with('user')
            ->withCount(['likes', 'comments', 'reposts'])
            ->where('id', $id);

        if ($user) {
            $query->withExists(['likes as liked_by_user' => function ($query) use ($user) {
                $query->where('user_id', $user->id);
            }]);
            $query->withExists(['favorites as favorited_by_user' => function ($query) use ($user) {
                $query->where('user_id', $user->id);
            }]);
        }

        $video = $query->firstOrFail();

        // Une vidéo privée n'est visible que par son auteur
        if ($video->visibility === 'private' && (!$user || $user->id !== $video->user_id)) {
            return response()->json(['message' => 'Vidéo introuvable'], 404);
        }

        $this->annotateFollowState($video, $user);

        return response()->json($video, 200);
    }

    // Signaler une vidéo (une fois par personne et par vidéo)
    public function report(Request $request, int $id)
    {
        $video = Video::findOrFail($id);
        $user = $request->user();

        if ($video->user_id === $user->id) {
            return response()->json(['message' => 'Tu ne peux pas signaler ta propre vidéo.'], 422);
        }

        $data = $request->validate([
            'reason' => 'required|string|in:spam,inappropriate,violence,hate,misinformation,other',
            'details' => 'nullable|string|max:500',
        ]);

        \App\Models\VideoReport::updateOrCreate(
            ['reporter_id' => $user->id, 'video_id' => $video->id],
            ['reason' => $data['reason'], 'details' => $data['details'] ?? null, 'status' => 'pending']
        );

        return response()->json(['message' => 'Merci, ton signalement a été envoyé.'], 201);
    }

    // Épingler / désépingler une de ses vidéos (3 maximum)
    public function togglePin(Request $request, int $id)
    {
        $video = Video::findOrFail($id);

        if ($request->user()->id !== $video->user_id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        if ($video->pinned_at) {
            $video->pinned_at = null;
            $video->save();

            return response()->json(['pinned' => false, 'pinned_at' => null], 200);
        }

        $pinnedCount = Video::where('user_id', $video->user_id)
            ->whereNotNull('pinned_at')
            ->count();

        if ($pinnedCount >= 3) {
            return response()->json(['message' => 'Vous pouvez épingler 3 vidéos maximum.'], 422);
        }

        $video->pinned_at = now();
        $video->save();

        return response()->json(['pinned' => true, 'pinned_at' => $video->pinned_at], 200);
    }

//temporaire
public function testVideoStorage()
{
    $path = 'videos/lcBJZAWEcllUG5Fcmn94Kd0oSTjNZfk7ZdNp9X1j.mp4';

    return response()->json([
        'exists' => Storage::disk('public')->exists($path),
        'path' => Storage::disk('public')->path($path),
        'url' => '/storage/' . $path,
    ]);
}

//supression de video
    /** Brouillons du membre connecté. */
    public function drafts(Request $request)
    {
        return response()->json([
            'data' => Video::withoutGlobalScope('published')->with('user')
                ->where('user_id', $request->user()->id)->where('is_draft', true)
                ->latest()->get(),
        ]);
    }

    public function publishDraft(Request $request, int $id)
    {
        $video = Video::withoutGlobalScope('published')
            ->where('user_id', $request->user()->id)->where('is_draft', true)->findOrFail($id);
        $video->forceFill(['is_draft' => false, 'visibility' => 'public', 'created_at' => now()])->save();

        try {
            app(PointService::class)->addPoints($request->user(), PointService::ACTION_PUBLISH, "Publication de : " . ($video->title ?: 'nouvelle vidéo'));
        } catch (\Throwable $e) {
            Log::warning('Video publish points failed: ' . $e->getMessage());
        }

        \App\Services\FollowerNotifier::send($request->user(), 'new_video', 'video', $video->id, "{$request->user()->name} a publié une nouvelle vidéo", 3);

        return response()->json(['message' => 'Vidéo publiée', 'video' => $video]);
    }

    public function destroy(Request $request, int $id)
    {
        $video = Video::withoutGlobalScope('published')->findOrFail($id);

        if ($request->user()->id !== $video->user_id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        if ($video->video_path) {
            $videoPath = $video->video_path;
            if (str_starts_with($videoPath, '/storage/')) {
                $videoPath = substr($videoPath, 9);
            } elseif (str_contains($videoPath, '/storage/')) {
                $videoPath = explode('/storage/', $videoPath, 2)[1];
            }
            Storage::disk('public')->delete($videoPath);
        }

        if ($video->thumbnail_path) {
            $thumbnailPath = $video->thumbnail_path;
            if (str_starts_with($thumbnailPath, '/storage/')) {
                $thumbnailPath = substr($thumbnailPath, 9);
            } elseif (str_contains($thumbnailPath, '/storage/')) {
                $thumbnailPath = explode('/storage/', $thumbnailPath, 2)[1];
            }
            Storage::disk('public')->delete($thumbnailPath);
        }

        $video->delete();

        return response()->json(['message' => 'Vidéo supprimée avec succès'], 200);
    }
}