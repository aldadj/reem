<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserPoint;
use App\Models\PointTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class UserPointController extends Controller
{
    /**
     * Récupère le solde actuel et le niveau de l'utilisateur.
     */
    public function balance(Request $request): JsonResponse
    {
        $points = UserPoint::firstOrCreate(
            ['user_id' => $request->user()->id],
            ['points' => 0, 'level' => 'Créateur Débutant']
        );

        return response()->json($points);
    }

    /**
     * Récupère l'historique des transactions de points.
     */
    public function history(Request $request): JsonResponse
    {
        $transactions = PointTransaction::where('user_id', $request->user()->id)
            ->latest()
            ->paginate(20);

        return response()->json($transactions);
    }
}
