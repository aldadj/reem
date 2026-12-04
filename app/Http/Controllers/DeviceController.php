<?php

namespace App\Http\Controllers;

use App\Models\DeviceToken;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    // L'appli envoie le jeton Firebase de l'appareil après connexion
    public function store(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:512',
            'platform' => 'nullable|string|max:20',
        ]);

        DeviceToken::updateOrCreate(
            ['token' => $data['token']],
            ['user_id' => $request->user()->id, 'platform' => $data['platform'] ?? null]
        );

        return response()->json(['message' => 'ok'], 200);
    }

    // Déconnexion : cet appareil ne reçoit plus les notifications de ce compte
    public function destroy(Request $request)
    {
        $token = (string) $request->input('token');
        DeviceToken::where('user_id', $request->user()->id)->where('token', $token)->delete();

        return response()->json(['message' => 'ok'], 200);
    }
}
