<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\PayDunya;
use App\Services\PaymentSettler;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Achat de pièces par Orange Money, Moov, Wave, carte... via PayDunya. */
class PaymentController extends Controller
{
    public function checkout(Request $request)
    {
        if (!PayDunya::configured()) {
            return response()->json(['message' => 'Les paiements ne sont pas encore activés.'], 503);
        }
        $data = $request->validate(['pack' => 'required|string|max:24']);
        $pack = collect(config('payments.packs'))->firstWhere('key', $data['pack']);
        if (!$pack) {
            return response()->json(['message' => 'Offre inconnue.'], 422);
        }

        $p = Payment::create([
            'user_id' => $request->user()->id,
            'pack_key' => $pack['key'],
            'coins' => $pack['coins'],
            'amount_xof' => $pack['price'],
            'status' => 'pending',
        ]);

        $base = rtrim((string) config('app.url'), '/');
        $inv = PayDunya::createInvoice(
            (int) $pack['price'],
            'REEM : ' . $pack['coins'] . ' pièces',
            ['payment_id' => $p->id, 'user_id' => $p->user_id],
            $base . '/api/payments/ipn',
            $base . '/api/payments/return',
            $base . '/api/payments/return'
        );
        if (!$inv) {
            $p->update(['status' => 'failed']);

            return response()->json(['message' => 'Le service de paiement ne répond pas. Réessaie dans un instant.'], 502);
        }
        $p->update(['provider_token' => $inv['token'], 'checkout_url' => $inv['url']]);

        return response()->json(['payment_id' => $p->id, 'checkout_url' => $inv['url']], 201);
    }

    // L'application demande si le paiement est passé ; on vérifie chez PayDunya
    public function show(Request $request, int $id)
    {
        $p = Payment::where('user_id', $request->user()->id)->findOrFail($id);
        $p = PaymentSettler::settle($p);

        return response()->json([
            'id' => $p->id,
            'status' => $p->status,
            'coins' => (int) $p->coins,
            'balance' => (int) WalletService::get($p->user_id)->coins,
        ]);
    }

    // Appelé par PayDunya (serveur à serveur) — signature vérifiée, puis état redemandé à PayDunya
    public function ipn(Request $request)
    {
        $data = $request->input('data');
        if (!is_array($data) || !PayDunya::validHash($data['hash'] ?? null)) {
            Log::warning('IPN PayDunya rejeté (signature)');

            return response('forbidden', 403);
        }
        $token = $data['invoice']['token'] ?? ($data['token'] ?? null);
        $p = $token ? Payment::where('provider_token', $token)->first() : null;
        if ($p) {
            PaymentSettler::settle($p);
        }

        return response('ok', 200);
    }

    // Page affichée au client après le paiement (dans le navigateur)
    public function back(Request $request)
    {
        $token = (string) $request->query('token', '');
        $p = $token !== '' ? Payment::where('provider_token', $token)->first() : null;
        if ($p) {
            $p = PaymentSettler::settle($p);
        }
        $status = $p?->status ?? 'unknown';
        $front = e((string) config('payments.front_url'));

        [$icon, $title, $text] = match ($status) {
            'completed' => ['✅', 'Paiement reçu', e(($p->coins ?? 0) . ' pièces ont été ajoutées à ton compte REEM.')],
            'pending' => ['⏳', 'Paiement en cours', 'Ton paiement n’est pas encore confirmé. Reviens dans REEM : tes pièces arrivent dès la confirmation.'],
            default => ['⚠️', 'Paiement non abouti', 'Aucune pièce n’a été débitée. Tu peux réessayer depuis REEM.'],
        };

        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>REEM</title>'
            . '<style>body{margin:0;background:#0B0714;color:#fff;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px}'
            . '.c{max-width:380px;text-align:center}.i{font-size:64px}h1{font-size:24px;margin:12px 0 8px}p{color:#ffffffb3;line-height:1.5}'
            . 'a{display:inline-block;margin-top:20px;padding:14px 28px;border-radius:30px;background:linear-gradient(90deg,#8F55FF,#FF8A2B);color:#fff;text-decoration:none;font-weight:800}</style></head>'
            . '<body><div class="c"><div class="i">' . $icon . '</div><h1>' . $title . '</h1><p>' . $text . '</p><a href="' . $front . '">Retourner à REEM</a></div></body></html>';

        return response($html, 200)->header('Content-Type', 'text/html; charset=utf-8');
    }
}
