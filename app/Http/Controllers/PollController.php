<?php

namespace App\Http\Controllers;

use App\Models\Video;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Sondages et quiz attachés aux vidéos. */
class PollController extends Controller
{
    public function show(int $id)
    {
        return response()->json(['poll' => $this->payload($id, auth('sanctum')->id())]);
    }

    public function store(Request $request, int $id)
    {
        abort_unless((int) Video::findOrFail($id)->user_id === (int) $request->user()->id, 403);
        $data = $request->validate([
            'question' => 'required|string|max:120',
            'options' => 'required|array|min:2|max:4',
            'options.*' => 'required|string|max:40',
            'correct' => 'nullable|integer|min:0|max:3',
        ]);
        abort_if(DB::table('polls')->where('video_id', $id)->exists(), 409, 'Sondage déjà créé.');
        DB::table('polls')->insert([
            'video_id' => $id,
            'question' => $data['question'],
            'options' => json_encode(array_values($data['options'])),
            'correct' => $data['correct'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['poll' => $this->payload($id, $request->user()->id)], 201);
    }

    public function vote(Request $request, int $id)
    {
        $poll = DB::table('polls')->where('video_id', $id)->first();
        abort_unless($poll, 404);
        $choice = (int) $request->validate(['choice' => 'required|integer|min:0'])['choice'];
        abort_if($choice >= count(json_decode($poll->options, true)), 422);
        // Un seul vote par membre, non modifiable
        DB::table('poll_votes')->insertOrIgnore([
            'poll_id' => $poll->id, 'user_id' => $request->user()->id, 'choice' => $choice,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['poll' => $this->payload($id, $request->user()->id)]);
    }

    public function destroy(Request $request, int $id)
    {
        abort_unless((int) Video::findOrFail($id)->user_id === (int) $request->user()->id, 403);
        $pollId = DB::table('polls')->where('video_id', $id)->value('id');
        DB::table('poll_votes')->where('poll_id', $pollId)->delete();
        DB::table('polls')->where('id', $pollId)->delete();

        return response()->json(['poll' => null]);
    }

    private function payload(int $videoId, $userId): ?array
    {
        $poll = DB::table('polls')->where('video_id', $videoId)->first();
        $video = $poll ? Video::find($videoId) : null;
        if (!$video || ($video->visibility === 'private' && (int) $video->user_id !== (int) $userId)) {
            return null;
        }
        $counts = DB::table('poll_votes')->where('poll_id', $poll->id)
            ->selectRaw('choice, count(*) as total')->groupBy('choice')->pluck('total', 'choice');
        $mine = $userId ? DB::table('poll_votes')->where('poll_id', $poll->id)->where('user_id', $userId)->value('choice') : null;
        $revealed = $mine !== null || (int) $video->user_id === (int) $userId;
        $options = json_decode($poll->options, true);

        return [
            'question' => $poll->question,
            'options' => $options,
            'mine' => $mine === null ? null : (int) $mine,
            // Résultats et bonne réponse seulement après avoir voté
            'counts' => $revealed ? array_map(fn ($i) => (int) ($counts[$i] ?? 0), array_keys($options)) : null,
            'correct' => $revealed && $poll->correct !== null ? (int) $poll->correct : null,
        ];
    }
}
