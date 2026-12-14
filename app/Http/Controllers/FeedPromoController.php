<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductLike;
use App\Models\Series;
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
        $product = Product::findOrFail($id);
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
}
