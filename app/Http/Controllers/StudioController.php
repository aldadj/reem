<?php

namespace App\Http\Controllers;

use App\Models\Live;
use App\Models\PromotionRequest;
use App\Models\Series;
use App\Models\Video;
use App\Models\VideoView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
        ]);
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
