<?php

namespace App\Http\Controllers;

use App\Models\Live;
use App\Models\PromotionRequest;
use App\Models\Series;
use App\Models\Video;
use App\Models\VideoView;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Reem Studio : tableau de bord du créateur + demandes de promotion. */
class StudioController extends Controller
{
    public function overview(Request $request)
    {
        $user = $request->user();

        $videos = Video::where('user_id', $user->id)
            ->withCount(['likes', 'comments', 'reposts'])
            ->orderByDesc('created_at')->limit(50)->get();
        $ids = $videos->pluck('id');

        $views = $ids->isEmpty() ? collect() : VideoView::whereIn('video_id', $ids)
            ->select('video_id', DB::raw('count(*) as c'))->groupBy('video_id')->pluck('c', 'video_id');

        $rows = $videos->map(fn ($v) => [
            'id' => $v->id,
            'title' => $v->title,
            'thumbnail_path' => $v->thumbnail_path,
            'created_at' => optional($v->created_at)->toIso8601String(),
            'views' => (int) ($views[$v->id] ?? 0),
            'likes' => $v->likes_count,
            'comments' => $v->comments_count,
            'reposts' => $v->reposts_count,
        ])->values();

        return response()->json([
            'totals' => [
                'videos' => Video::where('user_id', $user->id)->count(),
                'views' => (int) $rows->sum('views'),
                'likes' => (int) $rows->sum('likes'),
                'comments' => (int) $rows->sum('comments'),
                'reposts' => (int) $rows->sum('reposts'),
                'followers' => $user->followers()->count(),
                'following' => $user->following()->count(),
                'lives' => Live::where('user_id', $user->id)->count(),
                'series' => Series::where('user_id', $user->id)->count(),
            ],
            'videos' => $rows,
            'series' => $this->series($user, $ids),
        ]);
    }

    /** Courbes : nombre par jour sur les 28 derniers jours (le plus ancien en premier). */
    private function series($user, $ids): array
    {
        $days = 28;
        $from = Carbon::now()->subDays($days - 1)->startOfDay();
        $labels = [];
        for ($i = 0; $i < $days; $i++) {
            $labels[] = $from->copy()->addDays($i)->toDateString();
        }

        $fill = function ($query, string $table) use ($labels, $from) {
            $out = array_fill_keys($labels, 0);
            try {
                if (! Schema::hasColumn($table, 'created_at')) {
                    return array_values($out);
                }
                $rows = $query->where($table . '.created_at', '>=', $from)
                    ->select(DB::raw('DATE(' . $table . '.created_at) as d'), DB::raw('count(*) as c'))
                    ->groupBy('d')->get();
                foreach ($rows as $r) {
                    $d = substr((string) $r->d, 0, 10);
                    if (isset($out[$d])) {
                        $out[$d] = (int) $r->c;
                    }
                }
            } catch (\Throwable $e) {
                // une courbe vide vaut mieux qu'une erreur
            }

            return array_values($out);
        };

        $empty = array_fill(0, $days, 0);
        $views = $likes = $comments = $followers = $empty;

        if (! $ids->isEmpty()) {
            $views = $fill(VideoView::query()->whereIn('video_id', $ids), (new VideoView)->getTable());
            try {
                $lm = (new Video)->likes()->getRelated();
                $likes = $fill($lm->newQuery()->whereIn('video_id', $ids), $lm->getTable());
                $cm = (new Video)->comments()->getRelated();
                $comments = $fill($cm->newQuery()->whereIn('video_id', $ids), $cm->getTable());
            } catch (\Throwable $e) {
            }
        }
        try {
            $rel = $user->followers();
            $followers = $fill(DB::table($rel->getTable())->where($rel->getQualifiedForeignPivotKeyName(), $user->id), $rel->getTable());
        } catch (\Throwable $e) {
        }

        return compact('labels', 'views', 'likes', 'comments', 'followers');
    }

    public function promotions(Request $request)
    {
        return response()->json(PromotionRequest::where('user_id', $request->user()->id)->orderByDesc('id')->limit(50)->get());
    }

    public function promote(Request $request)
    {
        $data = $request->validate([
            'video_id' => 'required|integer',
            'budget' => 'required|integer|min:500|max:5000000',
            'days' => 'required|integer|min:1|max:30',
            'note' => 'nullable|string|max:500',
        ]);
        Video::where('user_id', $request->user()->id)->findOrFail($data['video_id']);

        $p = PromotionRequest::create($data + ['user_id' => $request->user()->id, 'status' => 'pending']);

        return response()->json($p, 201);
    }
}
