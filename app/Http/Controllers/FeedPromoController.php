<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductLike;
use App\Models\Series;
use App\Models\FeedComment;
use App\Models\FeedFavorite;
use App\Models\FeedLike;
use App\Services\WalletService;
use Illuminate\Http\Request;

/**
 * Publications « sponsorisées » glissées dans le fil d'accueil :
 *  - des articles de « Vendre sur REEM » (bouton Acheter) ;
 *  - le PREMIER épisode des séries (mini-dramas) publiées (bouton Suivant ensuite).
 */
class FeedPromoController extends Controller
{
    public function index(Request $request)
    {
        $promos = [];
        $me = $request->user('sanctum');

        $products = Product::with('seller:id,name,profile_photo_path')
            ->where('status', 'active')->where('stock', '>', 0)
            ->inRandomOrder()->limit(6)->get();
        foreach ($products as $p) {
            $images = is_array($p->images) ? $p->images : [];
            if (empty($images)) {
                continue;
            }
            $promos[] = [
                'type' => 'product',
                'id' => $p->id,
                'title' => $p->title,
                'description' => $p->description,
                'price_xof' => (int) $p->price_xof,
                'price_coins' => (int) ceil($p->price_xof / WalletService::coinValue()),
                'images' => $images,
                'city' => $p->city,
                'likes_count' => ProductLike::where('product_id', $p->id)->count(),
                'liked' => $me ? ProductLike::where('product_id', $p->id)->where('user_id', $me->id)->exists() : false,
                'favorited' => $me ? FeedFavorite::where('target_type', 'product')->where('target_id', $p->id)->where('user_id', $me->id)->exists() : false,
                'comments_count' => FeedComment::where('target_type', 'product')->where('target_id', $p->id)->count(),
                'seller' => $p->seller ? [
                    'id' => $p->seller->id,
                    'name' => $p->seller->name,
                    'profile_photo_path' => $p->seller->profile_photo_path,
                ] : null,
            ];
        }

        $series = Series::where('status', 'published')
            ->with(['user:id,name,profile_photo_path', 'episodes'])
            ->inRandomOrder()->limit(6)->get();
        $dramas = [];
        foreach ($series as $s) {
            $first = $s->episodes->sortBy('number')->first();
            if (!$first) {
                continue;
            }
            $open = (int) $s->price_coins <= 0 || (int) $s->free_episodes >= 1;
            $dramas[] = [
                'type' => 'series',
                'id' => $s->id,
                'title' => $s->title,
                'description' => $s->description,
                'season_number' => $s->season_number,
                'episodes_count' => $s->episodes->count(),
                'likes_count' => FeedLike::where('target_type', 'series')->where('target_id', $s->id)->count(),
                'liked' => $me ? FeedLike::where('target_type', 'series')->where('target_id', $s->id)->where('user_id', $me->id)->exists() : false,
                'favorited' => $me ? FeedFavorite::where('target_type', 'series')->where('target_id', $s->id)->where('user_id', $me->id)->exists() : false,
                'comments_count' => FeedComment::where('target_type', 'series')->where('target_id', $s->id)->count(),
                'price_coins' => (int) $s->price_coins,
                'cover' => $s->cover_path ?: $first->thumbnail_path,
                'episode_title' => $first->title,
                // premier épisode payant : jamais d'adresse vidéo envoyée
                'video_path' => $open ? $first->video_path : null,
                'user' => $s->user ? [
                    'id' => $s->user->id,
                    'name' => $s->user->name,
                    'profile_photo_path' => $s->user->profile_photo_path,
                ] : null,
            ];
        }

        // On alterne article / série pour que le fil reste varié
        $out = [];
        $n = max(count($promos), count($dramas));
        for ($i = 0; $i < $n; $i++) {
            if (isset($dramas[$i])) {
                $out[] = $dramas[$i];
            }
            if (isset($promos[$i])) {
                $out[] = $promos[$i];
            }
        }

        return response()->json(['promos' => $out]);
    }

    /** Aimer / ne plus aimer un article (bascule). */
    public function like(Request $request, int $id)
    {
        $product = Product::where('status', 'active')->where('stock', '>', 0)->findOrFail($id);
        $user = $request->user();
        $existing = ProductLike::where('product_id', $product->id)->where('user_id', $user->id)->first();
        if ($existing) {
            $existing->delete();
            $liked = false;
        } else {
            ProductLike::firstOrCreate(['product_id' => $product->id, 'user_id' => $user->id]);
            $liked = true;
        }

        return response()->json([
            'liked' => $liked,
            'likes_count' => ProductLike::where('product_id', $product->id)->count(),
        ]);
    }

    public function likeSeries(Request $request, int $id)
    {
        Series::where('status', 'published')->findOrFail($id);
        $userId = $request->user()->id;
        $where = ['target_type' => 'series', 'target_id' => $id, 'user_id' => $userId];
        $liked = FeedLike::where($where)->exists();
        if ($liked) {
            FeedLike::where($where)->delete();
            $liked = false;
        } else {
            FeedLike::firstOrCreate($where);
            $liked = true;
        }

        return response()->json([
            'liked' => $liked,
            'likes_count' => FeedLike::where('target_type', 'series')->where('target_id', $id)->count(),
        ]);
    }

    public function toggleFavorite(Request $request, string $type, int $id)
    {
        $this->assertTarget($type, $id);
        $where = ['target_type' => $type, 'target_id' => $id, 'user_id' => $request->user()->id];
        $favorited = FeedFavorite::where($where)->exists();
        if ($favorited) {
            FeedFavorite::where($where)->delete();
            $favorited = false;
        } else {
            FeedFavorite::firstOrCreate($where);
            $favorited = true;
        }

        return response()->json(['favorited' => $favorited]);
    }

    public function comments(string $type, int $id)
    {
        $this->assertTarget($type, $id);
        $comments = FeedComment::with('user:id,name,profile_photo_path')
            ->where('target_type', $type)
            ->where('target_id', $id)
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json(['data' => $comments]);
    }

    public function addComment(Request $request, string $type, int $id)
    {
        $this->assertTarget($type, $id);
        $data = $request->validate(['comment' => 'required|string|min:1|max:1000']);
        $comment = FeedComment::create([
            'target_type' => $type,
            'target_id' => $id,
            'user_id' => $request->user()->id,
            'comment' => trim($data['comment']),
        ]);
        $comment->load('user:id,name,profile_photo_path');

        return response()->json(['comment' => $comment], 201);
    }

    private function assertTarget(string $type, int $id): void
    {
        abort_unless(in_array($type, ['product', 'series'], true), 404);
        if ($type === 'product') {
            Product::where('status', 'active')->findOrFail($id);
            return;
        }
        Series::where('status', 'published')->findOrFail($id);
    }
}
