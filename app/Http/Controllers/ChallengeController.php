<?php

namespace App\Http\Controllers;

use App\Models\PointTransaction;
use App\Models\UserPoint;
use App\Models\Video;
use App\Services\PointService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Défi de la semaine : un thème, un hashtag, un classement aux « j'aime ». */
class ChallengeController extends Controller
{
    private const THEMES = [
        ['10 secondes de danse', 'DefiDanse'],
        ['Imite ton tonton', 'DefiTonton'],
        ['Ta meilleure blague', 'DefiRire'],
        ['Cuisine du pays', 'DefiCuisine'],
        ['Montre ton talent', 'DefiTalent'],
        ['Ton quartier en vidéo', 'DefiQuartier'],
    ];

    private const PRIZES = [100, 60, 30];

    public function show()
    {
        $start = now()->startOfWeek();
        $this->reward($start->copy()->subWeek());
        [$title, $tag] = $this->theme($start);

        return response()->json([
            'title' => $title,
            'hashtag' => $tag,
            'ends_at' => $start->copy()->endOfWeek()->toIso8601String(),
            'prizes' => self::PRIZES,
            'ranking' => $this->ranking($start),
        ]);
    }

    private function theme(Carbon $start): array
    {
        return self::THEMES[$start->isoWeek() % count(self::THEMES)];
    }

    /** Meilleure vidéo publique de chaque membre publiée dans la semaine. */
    private function ranking(Carbon $start)
    {
        $tag = mb_strtolower($this->theme($start)[1]);

        return Video::with('user')
            ->withCount(['likes' => fn ($q) => $q->whereColumn('likes.user_id', '!=', 'videos.user_id')])
            ->whereBetween('videos.created_at', [$start, $start->copy()->endOfWeek()])
            ->where(fn ($q) => $q->whereNull('visibility')->orWhere('visibility', 'public'))
            ->whereRaw('LOWER(description) LIKE ?', ["%#{$tag}%"])
            ->orderByDesc('likes_count')->orderBy('videos.created_at')
            ->limit(200)->get()->unique('user_id')->take(10)->values();
    }

    /** Récompense la semaine terminée, une seule fois, à la première visite. */
    private function reward(Carbon $week): void
    {
        $key = $week->format('o-\WW');
        if (DB::table('challenge_rewards')->where('week', $key)->exists()) {
            return;
        }
        $winners = $this->ranking($week)->filter(fn ($v) => $v->likes_count > 0)->take(3)->values();
        DB::transaction(function () use ($winners, $key, $week) {
            foreach ($winners as $i => $video) {
                $added = DB::table('challenge_rewards')->insertOrIgnore([
                    'week' => $key, 'rank' => $i + 1, 'user_id' => $video->user_id,
                    'points' => self::PRIZES[$i], 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (!$added) {
                    continue;
                }
                $balance = UserPoint::firstOrCreate(['user_id' => $video->user_id], ['points' => 0, 'level' => 'Créateur Débutant']);
                $balance->increment('points', self::PRIZES[$i]);
                PointTransaction::create([
                    'user_id' => $video->user_id,
                    'type' => PointService::ACTION_PUBLISH,
                    'points_amount' => self::PRIZES[$i],
                    'description' => 'Défi « ' . $this->theme($week)[0] . ' » : place ' . ($i + 1),
                ]);
            }
        });
    }
}
