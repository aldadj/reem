<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Services\FeedRanker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FeedPreferenceController extends Controller
{
    /** « Pas intéressé » (cette vidéo) ou « Ne plus voir ce créateur ». */
    public function notInterested(Request $request)
    {
        $data = $request->validate([
            'video_id' => 'required|integer',
            'creator' => 'sometimes|boolean',
        ]);
        $user = $request->user();
        $video = Video::select('id', 'user_id', 'description')->find($data['video_id']);
        if (!$video) {
            return response()->json(['message' => 'Vidéo introuvable.'], 404);
        }

        DB::table('feed_hides')->insertOrIgnore([
            'user_id' => $user->id, 'kind' => 'video', 'target_id' => $video->id, 'created_at' => now(),
        ]);
        // Signal négatif : ce créateur et les mots-clés de cette vidéo comptent moins pour cette personne
        FeedRanker::bump($user->id, 'creator', (string) $video->user_id, -1.5);
        foreach (FeedRanker::tags($video->description) as $tag) {
            FeedRanker::bump($user->id, 'tag', $tag, -0.8);
        }

        if (!empty($data['creator']) && (int) $video->user_id !== (int) $user->id) {
            DB::table('feed_hides')->insertOrIgnore([
                'user_id' => $user->id, 'kind' => 'creator', 'target_id' => $video->user_id, 'created_at' => now(),
            ]);
        }

        return response()->json(['ok' => true]);
    }
}
