<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use App\Models\Comment;
use App\Models\CommentLike;
use App\Models\Conversation;
use App\Models\Favorite;
use App\Models\Like;
use App\Models\Message;
use App\Models\UserNotification;
use App\Models\Video;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use App\Services\AuthCodes;
use App\Services\MailSender;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    // Inscription
    public function register(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'profile_photo' => 'nullable|image|max:5120',
            'phone' => 'nullable|string|max:25',
        ]);

        $phone = $this->normalizePhone($request->input('phone'));
        if ($request->filled('phone')) {
            if (!$phone) {
                return response()->json(['message' => 'Numéro de téléphone invalide (8 chiffres).'], 422);
            }
            if (User::where('phone', $phone)->exists()) {
                return response()->json(['message' => 'Ce numéro est déjà utilisé par un autre compte.'], 422);
            }
        }

        $photoUrl = $request->file('profile_photo')
            ? $this->storeProfilePhoto($request->file('profile_photo'))
            : null;

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'profile_photo_path' => $photoUrl,
        ]);
        if ($phone) {
            $user->forceFill(['phone' => $phone])->save();
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user
        ], 201);
    }

    // Connexion
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Identifiants incorrects'], 401);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user
        ]);
    }

    // Envoie une photo de profil (Cloudinary, sinon disque local en secours)
    private function storeProfilePhoto($file): string
    {
        try {
            if (\App\Services\MediaStore::enabled()) {
                return \App\Services\MediaStore::upload($file->getRealPath(), 'reem/profiles', $file->getClientOriginalExtension() ?: 'jpg')['secure_url'];
            }
            $cloudinary = new \Cloudinary\Cloudinary();
            $result = $cloudinary->uploadApi()->upload($file->getRealPath(), [
                'resource_type' => 'image',
                'folder' => 'reem/profiles',
            ]);

            return $result['secure_url'];
        } catch (\Throwable $e) {
            $path = $file->store('profiles', 'public');

            return Storage::url($path);
        }
    }

    // Supprime l'ancien fichier seulement s'il est stocké sur notre disque
    private function forgetLocalPhoto(?string $photoPath): void
    {
        if ($photoPath && str_starts_with($photoPath, Storage::url(''))) {
            Storage::disk('public')->delete(str_replace(Storage::url(''), '', $photoPath));
        }
    }

    // Mise à jour de la photo de profil
    public function updateProfile(Request $request)
    {
        $request->validate([
            'profile_photo' => 'required|image|max:5120',
        ]);

        $user = $request->user();
        $this->forgetLocalPhoto($user->profile_photo_path);

        $user->profile_photo_path = $this->storeProfilePhoto($request->file('profile_photo'));
        $user->save();

        return response()->json([
            'message' => 'Profil mis à jour avec succès',
            'user' => $user
        ]);
    }

    // Photo de couverture du profil
    public function updateCover(Request $request)
    {
        $request->validate(['cover_photo' => 'required|image|max:5120']);

        $user = $request->user();
        $this->forgetLocalPhoto($user->cover_photo_path);
        $user->cover_photo_path = $this->storeProfilePhoto($request->file('cover_photo'));
        $user->save();

        return response()->json(['message' => 'Couverture mise à jour', 'user' => $user]);
    }

    public function deleteCover(Request $request)
    {
        $user = $request->user();
        $this->forgetLocalPhoto($user->cover_photo_path);
        $user->cover_photo_path = null;
        $user->save();

        return response()->json(['message' => 'Couverture supprimée', 'user' => $user]);
    }

    // Suppression de la photo de profil
    public function deleteProfilePhoto(Request $request)
    {
        $user = $request->user();

        $this->forgetLocalPhoto($user->profile_photo_path);
        $user->profile_photo_path = null;
        $user->save();

        return response()->json([
            'message' => 'Photo de profil supprimée',
            'user' => $user
        ]);
    }

    // Nom, nom d'utilisateur, bio, site web
    public function updateProfileInfo(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'name' => 'nullable|string|max:255',
            'username' => [
                'nullable',
                'string',
                'min:3',
                'max:30',
                'regex:/^[A-Za-z0-9_.]+$/',
                'unique:users,username,' . $user->id,
            ],
            'bio' => 'nullable|string|max:300',
            'website' => 'nullable|url|max:255',
            'phone' => 'nullable|string|max:25',
        ], [
            'username.regex' => 'Le nom d\'utilisateur ne peut contenir que des lettres, chiffres, points et tirets bas.',
            'username.unique' => 'Ce nom d\'utilisateur est déjà pris.',
            'website.url' => 'Le lien du site web n\'est pas valide (ex. https://exemple.com).',
        ]);

        if ($request->filled('name')) {
            $user->name = $request->name;
        }

        // Ces champs peuvent être vidés : une chaîne vide devient null
        foreach (['username', 'bio', 'website'] as $field) {
            if ($request->has($field)) {
                $value = trim((string) $request->input($field));
                $user->{$field} = $value === '' ? null : $value;
            }
        }

        if ($request->has('phone')) {
            $raw = trim((string) $request->input('phone'));
            if ($raw === '') {
                $user->phone = null;
            } else {
                $phone = $this->normalizePhone($raw);
                if (!$phone) {
                    return response()->json(['message' => 'Numéro de téléphone invalide (8 chiffres).'], 422);
                }
                if (User::where('phone', $phone)->where('id', '!=', $user->id)->exists()) {
                    return response()->json(['message' => 'Ce numéro est déjà utilisé par un autre compte.'], 422);
                }
                $user->phone = $phone;
            }
        }

        $user->save();

        return response()->json([
            'message' => 'Profil mis à jour avec succès',
            'user' => $user,
        ]);
    }

    // Changement de mot de passe
    public function changePassword(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'password' => 'required|string|min:8|confirmed',
        ], [
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
            'password.min' => 'Le nouveau mot de passe doit contenir au moins 8 caractères.',
        ]);

        // Les comptes créés avec Google n'ont pas de mot de passe connu : pas d'ancien mot de passe demandé
        if (!$user->signed_up_with_google) {
            $request->validate(['current_password' => 'required|string']);

            if (!Hash::check($request->current_password, $user->password)) {
                return response()->json(['message' => 'Le mot de passe actuel est incorrect.'], 422);
            }
        }

        $user->password = $request->password;
        $user->signed_up_with_google = false;
        $user->save();

        // On garde la session actuelle, on déconnecte les autres appareils
        $currentTokenId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentTokenId, fn ($query) => $query->where('id', '!=', $currentTokenId))->delete();

        return response()->json(['message' => 'Mot de passe modifié avec succès.']);
    }

    // Suppression définitive du compte
    public function deleteAccount(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'confirmation' => 'required|in:SUPPRIMER',
        ], [
            'confirmation.in' => 'Tapez SUPPRIMER pour confirmer.',
        ]);

        if (!$user->signed_up_with_google) {
            $request->validate(['password' => 'required|string']);

            if (!Hash::check($request->password, $user->password)) {
                return response()->json(['message' => 'Mot de passe incorrect.'], 422);
            }
        }

        DB::transaction(function () use ($user) {
            $this->forgetLocalPhoto($user->profile_photo_path);

            // Contenus liés à ses vidéos
            $videoIds = Video::where('user_id', $user->id)->pluck('id');
            Comment::whereIn('video_id', $videoIds)->delete();
            Like::whereIn('video_id', $videoIds)->delete();
            Favorite::whereIn('video_id', $videoIds)->delete();
            Video::where('user_id', $user->id)->delete();

            // Ses propres interactions sur les vidéos des autres
            CommentLike::where('user_id', $user->id)->delete();
            Like::where('user_id', $user->id)->delete();
            Favorite::where('user_id', $user->id)->delete();
            Comment::where('user_id', $user->id)->delete();

            UserNotification::where('user_id', $user->id)->orWhere('actor_id', $user->id)->delete();

            $user->following()->detach();
            $user->followers()->detach();

            // Messagerie
            $user->conversations()->detach();
            Message::where('sender_id', $user->id)->delete();
            Conversation::doesntHave('participants')->each(function ($conversation) {
                $conversation->messages()->delete();
                $conversation->delete();
            });

            $user->tokens()->delete();
            $user->delete();
        });

        return response()->json(['message' => 'Compte supprimé.']);
    }

    /**
     * Continuer avec Google : si un compte existe avec cet e-mail, on s'y connecte ; sinon on le crée.
     * Accepte le jeton d'identité (token) ou le jeton d'accès (access_token). Dans les deux cas Google
     * confirme pour QUELLE application le jeton a été émis : on refuse tout jeton d'une autre application.
     */
    public function googleLogin(Request $request)
    {
        $request->validate([
            'token' => 'nullable|string|max:4096',
            'access_token' => 'nullable|string|max:4096',
        ]);
        // Tolérance : un jeton d'accès envoyé par erreur dans « token » avec le préfixe « access: » (ancienne appli)
        if (str_starts_with((string) $request->input('token'), 'access:')) {
            $request->merge(['access_token' => substr((string) $request->input('token'), 7), 'token' => null]);
        }
        if (!$request->filled('token') && !$request->filled('access_token')) {
            return response()->json(['message' => 'Jeton Google manquant.'], 422);
        }

        $allowed = array_values(array_filter(array_map('trim', explode(',', (string) (config('services.google.client_id') ?: env('GOOGLE_CLIENT_ID', ''))))));
        if (empty($allowed)) {
            return response()->json(['message' => 'Google client ID non configuré sur le serveur (variable GOOGLE_CLIENT_ID).'], 500);
        }

        try {
            if ($request->filled('token')) {
                $res = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $request->input('token')]);
                $audOk = fn ($p) => in_array($p['aud'] ?? '', $allowed, true);
            } else {
                $res = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', ['access_token' => $request->input('access_token')]);
                $audOk = fn ($p) => in_array($p['aud'] ?? ($p['azp'] ?? ''), $allowed, true);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Google est injoignable. Réessaie dans un instant.'], 502);
        }
        if ($res->failed()) {
            $why = (string) ($res->json('error_description') ?? $res->json('error') ?? ('HTTP ' . $res->status()));
            \Illuminate\Support\Facades\Log::warning('Google login refusé : ' . $res->body());

            return response()->json(['message' => 'Jeton Google invalide ou expiré (' . mb_substr($why, 0, 120) . ').'], 401);
        }
        $payload = $res->json();
        if (!$audOk($payload)) {
            \Illuminate\Support\Facades\Log::warning('Google login : audience inattendue ' . ($payload['aud'] ?? '?') . ' / azp ' . ($payload['azp'] ?? '?'));

            return response()->json(['message' => 'Jeton Google non valide pour cette application (aud ' . substr((string) ($payload['aud'] ?? '?'), 0, 14) . '…).'], 401);
        }

        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $verified = ($payload['email_verified'] ?? false);
        if ($email === '' || !($verified === true || $verified === 'true' || $verified === 1 || $verified === '1')) {
            return response()->json(['message' => 'Adresse e-mail Google introuvable ou non vérifiée.'], 400);
        }

        // Nom et photo : avec un jeton d'accès, on les demande à Google
        $name = $payload['name'] ?? null;
        $picture = $payload['picture'] ?? null;
        if (!$name && $request->filled('access_token')) {
            try {
                $info = Http::timeout(10)->withToken($request->input('access_token'))->get('https://www.googleapis.com/oauth2/v3/userinfo')->json();
                $name = $info['name'] ?? null;
                $picture = $picture ?: ($info['picture'] ?? null);
            } catch (\Throwable $e) {
            }
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (!$user) {
            // Première connexion : Google a déjà confirmé cette adresse (email_verified) → on crée le compte tout de suite,
            // sans code par e-mail.
            $user = User::create([
                'name' => $name ?: Str::before($email, '@'),
                'email' => $email,
                'password' => Hash::make(Str::random(40)),
                'profile_photo_path' => $picture ?: null,
                'signed_up_with_google' => true,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
        }
        if (!$user->profile_photo_path && !empty($picture)) {
            $user->profile_photo_path = $picture;
            $user->save();
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
            'is_new' => $user->wasRecentlyCreated,
        ], 200);
    }

    // Confirmation du code reçu par e-mail : crée le compte Google
    public function googleConfirm(Request $request)
    {
        $d = $request->validate(['ticket' => 'required|string|max:100', 'code' => 'required|string|max:10']);
        $r = AuthCodes::check($d['ticket'], 'google_signup', $d['code']);
        if (!$r['ok']) {
            return response()->json(['message' => $r['message']], 422);
        }
        $row = $r['row'];
        $email = strtolower($row->email);
        $payload = $row->payload ?? [];

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        $created = false;
        if (!$user) {
            $user = User::create([
                'name' => $payload['name'] ?? Str::before($email, '@'),
                'email' => $email,
                'password' => Hash::make(Str::random(40)),
                'profile_photo_path' => $payload['picture'] ?? null,
                'signed_up_with_google' => true,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $created = true;
        }
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
            'is_new' => $created,
        ], $created ? 201 : 200);
    }

    // Renvoyer un code (nouveau ticket à utiliser ensuite)
    public function resendCode(Request $request)
    {
        $d = $request->validate(['ticket' => 'required|string|max:100']);
        $old = AuthCodes::findByTicket($d['ticket']);
        if (!$old) {
            return response()->json(['message' => 'Demande expirée. Recommence depuis le début.'], 422);
        }
        $issued = AuthCodes::issue($old->email, $old->purpose, $old->payload ?? [], $old->user_id);
        if (!$issued['ok']) {
            return response()->json(['message' => $issued['message']], 429);
        }
        $intro = $old->purpose === 'reset' ? 'Tu as demandé à réinitialiser ton mot de passe REEM.' : 'Confirme ton adresse e-mail pour créer ton compte REEM.';
        $subject = $old->purpose === 'reset' ? 'Ton code de récupération REEM' : 'Ton code de confirmation REEM';
        if (!MailSender::codeMail($old->email, $subject, $intro, $issued['code'])) {
            return response()->json(['message' => 'Impossible d’envoyer l’e-mail pour le moment.'], 502);
        }

        return response()->json(['ticket' => $issued['ticket'], 'message' => 'Nouveau code envoyé.']);
    }

    // Mot de passe oublié : par e-mail ou par numéro de téléphone du compte. Réponse identique que le compte existe ou non.
    public function forgotPassword(Request $request)
    {
        $d = $request->validate(['identifier' => 'required|string|max:120']);
        $id = trim($d['identifier']);
        $generic = 'Si un compte correspond, un code vient d’être envoyé à l’adresse e-mail du compte.';

        // Une demande par minute et par identifiant, que le compte existe ou non (n'apprend rien à un curieux)
        if (!Cache::add('forgot:' . sha1(strtolower($id)), 1, 60)) {
            return response()->json(['message' => 'Patiente une minute avant de redemander un code.'], 429);
        }

        $user = null;
        if (str_contains($id, '@')) {
            $user = User::whereRaw('LOWER(email) = ?', [strtolower($id)])->first();
        } else {
            $phone = $this->normalizePhone($id);
            if ($phone) {
                $user = User::where('phone', $phone)->first();
            }
        }

        $ticket = Str::random(48); // faux ticket si le compte n'existe pas
        if (!$user) {
            \Log::warning('REEM mot de passe oublié : aucun compte pour cet identifiant (' . (str_contains($id, '@') ? 'e-mail' : 'téléphone') . ')');
        } else {
            $issued = AuthCodes::issue(strtolower($user->email), 'reset', [], $user->id);
            if ($issued['ok']) {
                $ticket = $issued['ticket'];
                $sent = MailSender::codeMail($user->email, 'Ton code de récupération REEM', 'Tu as demandé à réinitialiser ton mot de passe REEM.', $issued['code']);
                \Log::warning('REEM mot de passe oublié : e-mail ' . ($sent ? 'envoyé à Brevo' : 'ÉCHEC (voir ligne Brevo/Envoi juste avant)') . ' pour le compte #' . $user->id);
            } else {
                \Log::warning('REEM mot de passe oublié : code non émis (' . ($issued['message'] ?? '?') . ')');
            }
        }

        return response()->json(['ticket' => $ticket, 'message' => $generic]);
    }

    public function resetPassword(Request $request)
    {
        $d = $request->validate([
            'ticket' => 'required|string|max:100',
            'code' => 'required|string|max:10',
            'password' => 'required|string|min:8|confirmed',
        ], ['password.min' => 'Le mot de passe doit contenir au moins 8 caractères.', 'password.confirmed' => 'Les deux mots de passe ne correspondent pas.']);

        $r = AuthCodes::check($d['ticket'], 'reset', $d['code']);
        if (!$r['ok']) {
            return response()->json(['message' => $r['message']], 422);
        }
        $user = User::find($r['row']->user_id);
        if (!$user) {
            return response()->json(['message' => 'Code invalide ou expiré.'], 422);
        }

        $user->password = $d['password'];
        $user->signed_up_with_google = false; // il a maintenant un mot de passe connu
        $user->save();
        $user->tokens()->delete();             // toutes les sessions ouvertes sont fermées

        // Connexion automatique juste après le changement
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Mot de passe modifié. Tu es connecté(e).',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ]);
    }

    // 8 chiffres du Burkina (le préfixe +226 / 00226 est retiré). Renvoie null si invalide.
    private function normalizePhone($raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);
        $digits = preg_replace('/^(00226|226)/', '', $digits);

        return preg_match('/^\d{8}$/', $digits) ? $digits : null;
    }
}
