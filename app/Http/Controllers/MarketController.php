<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Services\WalletService;
use Cloudinary\Cloudinary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * « Vendre sur REEM » : l'acheteur paie en PIÈCES ; l'argent du vendeur est gardé par REEM
 * jusqu'à ce que l'acheteur confirme la réception (ou après quelques jours sans litige).
 */
class MarketController extends Controller
{
    private function presentProduct(Product $p): array
    {
        $coins = (int) ceil($p->price_xof / WalletService::coinValue());

        return [
            'id' => $p->id,
            'title' => $p->title,
            'description' => $p->description,
            'price_xof' => (int) $p->price_xof,
            'price_coins' => $coins,
            'stock' => (int) $p->stock,
            'images' => $p->images ?? [],
            'city' => $p->city,
            'status' => $p->status,
            'seller' => $p->seller ? [
                'id' => $p->seller->id,
                'name' => $p->seller->name,
                'profile_photo_path' => $p->seller->profile_photo_path,
            ] : null,
        ];
    }

    private function presentOrder(Order $o): array
    {
        return [
            'id' => $o->id,
            'status' => $o->status,
            'quantity' => (int) $o->quantity,
            'total_xof' => (int) $o->total_xof,
            'coins_paid' => (int) $o->coins_paid,
            'seller_amount_xof' => (int) $o->seller_amount_xof,
            'delivery_name' => $o->delivery_name,
            'delivery_phone' => $o->delivery_phone,
            'delivery_city' => $o->delivery_city,
            'delivery_note' => $o->delivery_note,
            'created_at' => optional($o->created_at)->toIso8601String(),
            'product' => $o->product ? ['id' => $o->product->id, 'title' => $o->product->title, 'image' => ($o->product->images[0] ?? null)] : null,
            'buyer' => $o->buyer ? ['id' => $o->buyer->id, 'name' => $o->buyer->name] : null,
            'seller' => $o->seller ? ['id' => $o->seller->id, 'name' => $o->seller->name] : null,
        ];
    }

    // Public : catalogue (recherche ?q=, page ?page=)
    public function index(Request $request)
    {
        $q = Product::with('seller:id,name,profile_photo_path')->where('status', 'active')->where('stock', '>', 0);
        if ($term = trim((string) $request->query('q', ''))) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';
            $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('description', 'ilike', $like));
        }
        $page = $q->orderByDesc('id')->paginate(24);

        return response()->json([
            'data' => collect($page->items())->map(fn ($p) => $this->presentProduct($p))->values(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function show(int $id)
    {
        $p = Product::with('seller:id,name,profile_photo_path')->where('status', 'active')->findOrFail($id);

        return response()->json($this->presentProduct($p));
    }

    public function mine(Request $request)
    {
        $list = Product::with('seller:id,name,profile_photo_path')->where('seller_id', $request->user()->id)->orderByDesc('id')->get();

        return response()->json($list->map(fn ($p) => $this->presentProduct($p))->values());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:120',
            'description' => 'nullable|string|max:2000',
            'price_xof' => 'required|integer|min:100|max:5000000',
            'stock' => 'required|integer|min:1|max:9999',
            'city' => 'nullable|string|max:80',
            'images' => 'required|array|min:1|max:4',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        $urls = [];
        try {
            $cloud = \App\Services\MediaStore::enabled() ? null : new Cloudinary();
            foreach ($request->file('images') as $file) {
                if ($cloud === null) {
                    $urls[] = \App\Services\MediaStore::upload($file->getRealPath(), 'reem/products', $file->getClientOriginalExtension() ?: 'jpg')['secure_url'];
                    continue;
                }
                $res = $cloud->uploadApi()->upload($file->getRealPath(), ['resource_type' => 'image', 'folder' => 'reem/products']);
                $urls[] = $res['secure_url'];
            }
        } catch (\Throwable $e) {
            Log::error('Product image upload: ' . $e->getMessage());

            return response()->json(['message' => 'Envoi des photos impossible.'], 500);
        }

        $p = Product::create([
            'seller_id' => $request->user()->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'price_xof' => $data['price_xof'],
            'stock' => $data['stock'],
            'city' => $data['city'] ?? null,
            'images' => $urls,
            'status' => 'active',
        ]);
        $p->load('seller:id,name,profile_photo_path');

        return response()->json($this->presentProduct($p), 201);
    }

    // Masquer / réactiver / changer le stock
    public function update(Request $request, int $id)
    {
        $p = Product::where('seller_id', $request->user()->id)->findOrFail($id);
        $data = $request->validate([
            'stock' => 'nullable|integer|min:0|max:9999',
            'status' => 'nullable|in:active,hidden',
        ]);
        $p->update(array_filter($data, fn ($v) => $v !== null));

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, int $id)
    {
        Product::where('seller_id', $request->user()->id)->findOrFail($id)->update(['status' => 'hidden', 'stock' => 0]);

        return response()->json(['ok' => true]);
    }

    public function buy(Request $request, int $id)
    {
        $data = $request->validate([
            'quantity' => 'required|integer|min:1|max:50',
            'delivery_name' => 'required|string|max:120',
            'delivery_phone' => 'required|string|max:24',
            'delivery_city' => 'nullable|string|max:80',
            'delivery_note' => 'nullable|string|max:255',
        ]);
        $me = $request->user();

        try {
            $order = DB::transaction(function () use ($id, $me, $data) {
                $p = Product::lockForUpdate()->find($id);
                if (!$p || $p->status !== 'active') {
                    throw new \RuntimeException('Cet article n’est plus disponible.', 404);
                }
                if ((int) $p->seller_id === (int) $me->id) {
                    throw new \RuntimeException('Tu ne peux pas acheter ton propre article.', 422);
                }
                if ($p->stock < $data['quantity']) {
                    throw new \RuntimeException('Stock insuffisant.', 409);
                }
                $total = (int) $p->price_xof * (int) $data['quantity'];
                $coins = (int) ceil($total / WalletService::coinValue());
                $sellerAmount = (int) floor($total * (1 - (float) config('payments.sales_commission')));

                $o = Order::create([
                    'product_id' => $p->id,
                    'buyer_id' => $me->id,
                    'seller_id' => $p->seller_id,
                    'quantity' => $data['quantity'],
                    'total_xof' => $total,
                    'coins_paid' => $coins,
                    'seller_amount_xof' => $sellerAmount,
                    'status' => 'paid',
                    'delivery_name' => $data['delivery_name'],
                    'delivery_phone' => $data['delivery_phone'],
                    'delivery_city' => $data['delivery_city'] ?? null,
                    'delivery_note' => $data['delivery_note'] ?? null,
                ]);
                WalletService::spendCoins($me->id, $coins, 'order_payment', 'Achat : ' . $p->title, 'order', $o->id);
                $p->decrement('stock', (int) $data['quantity']);

                return $o;
            });
        } catch (\RuntimeException $e) {
            if (in_array($e->getCode(), [402, 404, 409, 422], true)) {
                return response()->json(['message' => $e->getMessage(), 'need_coins' => $e->getCode() === 402], (int) $e->getCode());
            }
            throw $e;
        }

        $order->load(['product', 'buyer:id,name', 'seller:id,name']);

        return response()->json($this->presentOrder($order), 201);
    }

    public function bought(Request $request)
    {
        $list = Order::with(['product', 'seller:id,name'])->where('buyer_id', $request->user()->id)->orderByDesc('id')->limit(60)->get();

        return response()->json($list->map(fn ($o) => $this->presentOrder($o))->values());
    }

    public function sold(Request $request)
    {
        $list = Order::with(['product', 'buyer:id,name'])->where('seller_id', $request->user()->id)->orderByDesc('id')->limit(60)->get();

        return response()->json($list->map(fn ($o) => $this->presentOrder($o))->values());
    }

    // Le vendeur annonce l'envoi
    public function ship(Request $request, int $id)
    {
        $o = Order::where('seller_id', $request->user()->id)->findOrFail($id);
        if ($o->status !== 'paid') {
            return response()->json(['message' => 'Commande déjà traitée.'], 422);
        }
        $o->update(['status' => 'shipped', 'shipped_at' => now()]);

        return response()->json(['ok' => true]);
    }

    // L'acheteur confirme la réception : l'argent est versé au vendeur
    public function confirm(Request $request, int $id)
    {
        $o = Order::where('buyer_id', $request->user()->id)->findOrFail($id);
        if (!self::complete($o->id, true)) {
            return response()->json(['message' => 'Cette commande ne peut pas être confirmée.'], 422);
        }

        return response()->json(['ok' => true]);
    }

    /** Verse l'argent au vendeur (une seule fois). */
    public static function complete(int $orderId, bool $needShipped): bool
    {
        return DB::transaction(function () use ($orderId, $needShipped) {
            $o = Order::lockForUpdate()->find($orderId);
            if (!$o || !in_array($o->status, $needShipped ? ['shipped'] : ['paid', 'shipped'], true)) {
                return false;
            }
            $o->update(['status' => 'completed', 'completed_at' => now()]);
            WalletService::addEarnings($o->seller_id, (int) $o->seller_amount_xof, 'order_sale', 'Vente confirmée (commande #' . $o->id . ')', 'order', $o->id);

            return true;
        });
    }

    // Annulation : l'acheteur avant l'envoi, ou le vendeur tant que ce n'est pas terminé → pièces rendues
    public function cancel(Request $request, int $id)
    {
        $me = $request->user();
        $o = Order::where(fn ($q) => $q->where('buyer_id', $me->id)->orWhere('seller_id', $me->id))->findOrFail($id);
        $isSeller = (int) $o->seller_id === (int) $me->id;

        $done = DB::transaction(function () use ($o, $isSeller) {
            $row = Order::lockForUpdate()->find($o->id);
            $allowed = $isSeller ? ['paid', 'shipped'] : ['paid'];
            if (!in_array($row->status, $allowed, true)) {
                return false;
            }
            $row->update(['status' => 'cancelled']);
            WalletService::addCoins($row->buyer_id, (int) $row->coins_paid, 'order_refund', 'Commande #' . $row->id . ' annulée : pièces rendues', 'order', $row->id);
            Product::where('id', $row->product_id)->increment('stock', (int) $row->quantity);

            return true;
        });
        if (!$done) {
            return response()->json(['message' => 'Cette commande ne peut plus être annulée.'], 422);
        }

        return response()->json(['ok' => true]);
    }
}
