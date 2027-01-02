<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OpportunityController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\UserPointController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\VideoController;
use App\Http\Controllers\ComposeController;
use App\Http\Controllers\MusicController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\StoryController;
use App\Http\Controllers\MusicLibraryController;
use App\Http\Controllers\DiscoverController;
use App\Http\Controllers\LiveController;
use App\Http\Controllers\SeriesController;
use App\Http\Controllers\FeedPromoController;
use App\Http\Controllers\StudioController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\GiftController;
use App\Http\Controllers\WithdrawalController;
use App\Http\Controllers\MarketController;
use App\Http\Controllers\AdminPaymentController;





/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// --- ROUTES PUBLIQUES ---
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/google-login', [AuthController::class, 'googleLogin'])->middleware('throttle:10,1');
Route::post('/google-confirm', [AuthController::class, 'googleConfirm'])->middleware('throttle:10,1');
Route::post('/auth/code/resend', [AuthController::class, 'resendCode'])->middleware('throttle:6,1');
Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:6,1');
Route::post('/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
Route::get('/lives', [LiveController::class, 'index']);
Route::post('/lives/{id}/join', [LiveController::class, 'join'])->whereNumber('id');
Route::get('/series', [SeriesController::class, 'index']);
Route::get('/series/{id}', [SeriesController::class, 'show'])->whereNumber('id');

// Paiement manuel Orange/Moov : boutique et cadeaux (publics)
Route::get('/gifts', [WalletController::class, 'gifts']);
Route::get('/feed/promos', [FeedPromoController::class, 'index'])->middleware('throttle:60,1');
Route::get('/products', [MarketController::class, 'index']);
Route::get('/products/{id}', [MarketController::class, 'show'])->whereNumber('id');
Route::get('/feed/{type}/{id}/comments', [FeedPromoController::class, 'comments'])->whereIn('type', ['product', 'series'])->whereNumber('id');


// Vidéos & Social
Route::get('/videos', [VideoController::class, 'index']);
Route::get('/music', [MusicController::class, 'index'])->middleware('throttle:60,1');
Route::get('/music/{id}/audio', [MusicController::class, 'audio'])->whereNumber('id')->middleware('throttle:60,1');
Route::get('/videos/for-you', [VideoController::class, 'forYou']);
Route::post('/videos/{id}/view', [VideoController::class, 'recordView'])->whereNumber('id')->middleware('throttle:120,1');
Route::post('/videos/events', [\App\Http\Controllers\VideoEventController::class, 'store'])->middleware('throttle:60,1');
Route::get('/videos/{id}/comments', [CommentController::class, 'index']);
// whereNumber : évite que "/users/following" soit pris pour un identifiant
Route::get('/users/{id}', [UserController::class, 'show'])->whereNumber('id');
Route::get('/users/{id}/videos', [VideoController::class, 'userVideosById'])->whereNumber('id');
Route::get('/users/{id}/connections', [UserController::class, 'connections'])->whereNumber('id');
Route::get('/users/{id}/reposted-videos', [VideoController::class, 'repostedVideosById'])->whereNumber('id');
// whereAlpha : évite que "/trending/hashtags" soit pris pour un identifiant
Route::get('/hashtags/{tag}/videos', [DiscoverController::class, 'hashtagVideos'])->middleware('throttle:60,1');
Route::get('/trending/hashtags', [DiscoverController::class, 'trendingHashtags'])->middleware('throttle:60,1');
Route::get('/trending/videos', [DiscoverController::class, 'trendingVideos'])->middleware('throttle:60,1');
Route::get('/videos/{id}/subtitles', [DiscoverController::class, 'subtitles'])->whereNumber('id')->middleware('throttle:20,1');

Route::get('/videos/{id}', [VideoController::class, 'show'])->whereNumber('id');
Route::get('/search', [SearchController::class, 'index'])->middleware('throttle:60,1');
Route::get('/search/suggestions', [SearchController::class, 'suggestions'])->middleware('throttle:60,1');

// Consultation des Opportunités et des Cours
Route::get('/opportunities', [OpportunityController::class, 'index']);
Route::get('/opportunities/{opportunity}', [OpportunityController::class, 'show']);
Route::get('/courses', [CourseController::class, 'index']);
Route::get('/courses/{course}', [CourseController::class, 'show']);


    // Lecture publique (le jeton, s'il existe, sert à marquer les favoris)
Route::prefix('music')->group(function () {
    Route::get('/trending', [MusicLibraryController::class, 'trending'])->middleware('throttle:60,1');
    Route::get('/popular', [MusicLibraryController::class, 'popular'])->middleware('throttle:60,1');
    Route::get('/new-releases', [MusicLibraryController::class, 'newReleases'])->middleware('throttle:60,1');
    Route::get('/for-you', [MusicLibraryController::class, 'forYou'])->middleware('throttle:60,1');
    Route::get('/search', [MusicLibraryController::class, 'search'])->middleware('throttle:40,1');
    Route::get('/genres', [MusicLibraryController::class, 'genres'])->middleware('throttle:60,1');
    Route::get('/artists', [MusicLibraryController::class, 'artists'])->middleware('throttle:60,1');
    Route::get('/artists/{id}', [MusicLibraryController::class, 'artist'])->whereNumber('id')->middleware('throttle:60,1');
    Route::get('/tracks/{id}', [MusicLibraryController::class, 'track'])->whereNumber('id')->middleware('throttle:60,1');
    Route::get('/tracks/{id}/preview', [MusicLibraryController::class, 'preview'])->whereNumber('id')->middleware('throttle:60,1');
    // Flux audio : uniquement avec un lien signé qui expire
    Route::get('/audio/{id}', [MusicLibraryController::class, 'audio'])->whereNumber('id')->middleware(['signed:relative', 'throttle:120,1'])->name('music.audio');
});

// --- ROUTES PROTÉGÉES (Sanctum) ---
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', function (Request $request) {
        $request->user()->currentAccessToken()?->delete();
        return response()->json(['message' => 'Déconnexion effectuée.']);
    })->middleware('throttle:10,1');

    Route::post('/videos/upload-url', [VideoController::class, 'uploadUrl']);
    
    Route::delete('/comments/{id}', [CommentController::class, 'destroy'])->whereNumber('id');
    Route::delete('/messages/{id}', [ConversationController::class, 'destroyMessage'])->whereNumber('id');
    Route::post('/messages/{id}/reactions', [ConversationController::class, 'react'])->whereNumber('id');
    Route::post('/messages/{id}/pin', [ConversationController::class, 'togglePin'])->whereNumber('id')->middleware('throttle:60,1');
    Route::get('/lives/mine', [LiveController::class, 'mine']);

    Route::get('/wallet', [WalletController::class, 'show']);
    Route::get('/wallet/transactions', [WalletController::class, 'transactions']);
    Route::delete('/wallet/transactions', [WalletController::class, 'clearTransactions']);
    Route::delete('/wallet/transactions/{id}', [WalletController::class, 'hideTransaction'])->whereNumber('id');
    Route::post('/coins/checkout', [PaymentController::class, 'checkout'])->middleware('throttle:10,1');
    Route::post('/payments/{id}/submit', [PaymentController::class, 'submit'])->whereNumber('id')->middleware('throttle:10,1');
    Route::post('/payments/{id}/cancel', [PaymentController::class, 'cancel'])->whereNumber('id');
    Route::get('/payments', [PaymentController::class, 'index']);
    Route::get('/payments/{id}', [PaymentController::class, 'show'])->whereNumber('id');
    Route::post('/gifts/send', [GiftController::class, 'send'])->middleware('throttle:60,1');
    Route::get('/withdrawals', [WithdrawalController::class, 'index']);
    Route::post('/withdrawals', [WithdrawalController::class, 'store'])->middleware('throttle:5,1');
    Route::post('/withdrawals/{id}/cancel', [WithdrawalController::class, 'cancel'])->whereNumber('id');
    
    // Administration (réservé aux e-mails de ADMIN_EMAILS, vérifié aussi côté serveur)
    Route::get('/admin/summary', [AdminPaymentController::class, 'summary']);
    Route::get('/admin/payments', [AdminPaymentController::class, 'payments']);
    Route::post('/admin/payments/{id}/approve', [AdminPaymentController::class, 'approve'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/admin/payments/{id}/reject', [AdminPaymentController::class, 'reject'])->whereNumber('id')->middleware('throttle:60,1');
    Route::get('/admin/withdrawals', [AdminPaymentController::class, 'withdrawals']);
    Route::post('/admin/withdrawals/{id}/paid', [AdminPaymentController::class, 'payWithdrawal'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/admin/withdrawals/{id}/reject', [AdminPaymentController::class, 'rejectWithdrawal'])->whereNumber('id')->middleware('throttle:60,1');
    
    Route::post('/series/{id}/unlock', [SeriesController::class, 'unlock'])->whereNumber('id');
    
    Route::get('/products/mine/list', [MarketController::class, 'mine']);
    Route::post('/products', [MarketController::class, 'store'])->middleware('throttle:20,1');
    Route::post('/products/{id}/like', [FeedPromoController::class, 'like'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/feed/{type}/{id}/favorite', [FeedPromoController::class, 'toggleFavorite'])->whereIn('type', ['product', 'series'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/feed/{type}/{id}/comments', [FeedPromoController::class, 'addComment'])->whereIn('type', ['product', 'series'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('/series/{id}/like', [FeedPromoController::class, 'likeSeries'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/series/{id}/favorite', [FeedPromoController::class, 'toggleFavorite'])->defaults('type', 'series')->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/series/{id}/comments', [FeedPromoController::class, 'addComment'])->defaults('type', 'series')->whereNumber('id')->middleware('throttle:30,1');
    Route::put('/products/{id}', [MarketController::class, 'update'])->whereNumber('id');
    Route::delete('/products/{id}', [MarketController::class, 'destroy'])->whereNumber('id');
    Route::post('/products/{id}/buy', [MarketController::class, 'buy'])->whereNumber('id')->middleware('throttle:20,1');
    Route::get('/orders/bought', [MarketController::class, 'bought']);
    Route::get('/orders/sold', [MarketController::class, 'sold']);
    Route::post('/orders/{id}/ship', [MarketController::class, 'ship'])->whereNumber('id');
    Route::post('/orders/{id}/confirm', [MarketController::class, 'confirm'])->whereNumber('id');
    Route::post('/orders/{id}/cancel', [MarketController::class, 'cancel'])->whereNumber('id');
    
    // Gestion des préférences de flux (feed)
    Route::post('/feed/not-interested', [\App\Http\Controllers\FeedPreferenceController::class, 'notInterested'])->middleware('throttle:60,1'); 
    
    //gestion des lives
    Route::post('/lives', [LiveController::class, 'start'])->middleware('throttle:20,1');
    Route::post('/lives/{id}/heartbeat', [LiveController::class, 'heartbeat'])->whereNumber('id');
    Route::post('/lives/{id}/end', [LiveController::class, 'end'])->whereNumber('id');

    // Gestion des séries
    Route::get('/series/mine/list', [SeriesController::class, 'mine']);
    Route::post('/series', [SeriesController::class, 'store']);
    Route::post('/series/{id}/episodes', [SeriesController::class, 'addEpisode'])->whereNumber('id');
    Route::delete('/series/{id}/episodes/{episodeId}', [SeriesController::class, 'removeEpisode'])->whereNumber('id')->whereNumber('episodeId');
    Route::post('/series/{id}/publish', [SeriesController::class, 'publish'])->whereNumber('id');
    Route::delete('/series/{id}', [SeriesController::class, 'destroy'])->whereNumber('id');

    // Gestion du studio (statistiques, promotions)
    Route::get('/studio/overview', [StudioController::class, 'overview']);
    Route::get('/promotions', [StudioController::class, 'promotions']);
    Route::post('/promotions', [StudioController::class, 'promote']);

// Gestion des favoris musicaux
    Route::get('/music/favorites', [MusicLibraryController::class, 'favorites']);
    Route::post('/music/favorites', [MusicLibraryController::class, 'addFavorite'])->middleware('throttle:60,1');
    Route::delete('/music/favorites/{id}', [MusicLibraryController::class, 'removeFavorite'])->whereNumber('id');
// Gestion des stories
    Route::get('/stories', [StoryController::class, 'index']);
    Route::get('/stories/active', [StoryController::class, 'active']);
    Route::get('/stories/user/{userId}', [StoryController::class, 'forUser'])->whereNumber('userId');
    Route::post('/stories', [StoryController::class, 'store'])->middleware('throttle:30,60');
    Route::delete('/stories/{id}', [StoryController::class, 'destroy'])->whereNumber('id');
    Route::post('/stories/{id}/view', [StoryController::class, 'view'])->whereNumber('id');
    Route::get('/stories/{id}/viewers', [StoryController::class, 'viewers'])->whereNumber('id');
    Route::post('/stories/{id}/like', [StoryController::class, 'like'])->whereNumber('id')->middleware('throttle:120,1');
    Route::get('/stories/{id}/comments', [StoryController::class, 'comments'])->whereNumber('id');
    Route::post('/stories/{id}/comments', [StoryController::class, 'addComment'])->whereNumber('id')->middleware('throttle:30,1');
    Route::delete('/stories/{id}/comments/{commentId}', [StoryController::class, 'deleteComment'])->whereNumber(['id', 'commentId']);
    // Gestion Profil
    Route::get('/user', function (Request $request) { return $request->user(); });
    Route::post('/user/profile-photo', [AuthController::class, 'updateProfile']);
    Route::put('/user/info', [AuthController::class, 'updateProfileInfo']);
    Route::post('/user/cover-photo', [AuthController::class, 'updateCover']);
    Route::delete('/user/cover-photo', [AuthController::class, 'deleteCover']);
    Route::delete('/user/photo', [AuthController::class, 'deleteProfilePhoto']);
    Route::put('/user/password', [AuthController::class, 'changePassword']);
    Route::delete('/user', [AuthController::class, 'deleteAccount']);
    Route::get('/users/search', [UserController::class, 'search']);
    Route::post('/users/{id}/profile-view', [UserController::class, 'trackProfileView'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('/users/{id}/follow', [UserController::class, 'toggleFollow']);
    Route::get('/users/following', [UserController::class, 'following']);
    Route::get('/users/friends', [UserController::class, 'friends']);

    // Mes vidéos et mes vidéos aimées (profil)
    Route::get('/user/videos', [VideoController::class, 'userVideos']);
    Route::get('/user/liked-videos', [VideoController::class, 'userLikedVideos']);
    Route::get('/user/favorite-videos', [VideoController::class, 'userFavoriteVideos']);

    // Notifications push : jeton Firebase de l'appareil
    Route::post('/devices', [\App\Http\Controllers\DeviceController::class, 'store']);
    Route::delete('/devices', [\App\Http\Controllers\DeviceController::class, 'destroy']);

    // Interactions Vidéos
    Route::get('/videos/friends', [VideoController::class, 'friends']);
    Route::get('/videos/following', [VideoController::class, 'following']);
    Route::post('/compose', [ComposeController::class, 'compose'])->middleware('throttle:10,1');
    Route::post('/videos', [VideoController::class, 'store'])->middleware('throttle:10,60');
    Route::delete('/videos/{id}', [VideoController::class, 'destroy']);
    Route::get('/drafts', [VideoController::class, 'drafts']);
    Route::post('/drafts/{id}/publish', [VideoController::class, 'publishDraft'])->whereNumber('id');
    Route::post('/videos/{id}/like', [VideoController::class, 'toggleLike'])->middleware('throttle:60,1');
    Route::post('/videos/{id}/pin', [VideoController::class, 'togglePin']);
    Route::post('/videos/{id}/report', [VideoController::class, 'report'])->middleware('throttle:20,1');
    Route::post('/comments/{id}/like', [CommentController::class, 'toggleLike']);
    Route::post('/videos/{id}/favorite', [VideoController::class, 'toggleFavorite'])->middleware('throttle:60,1');
    Route::post('/videos/{id}/repost', [VideoController::class, 'toggleRepost'])->whereNumber('id');
    Route::post('/videos/{videoId}/comments', [CommentController::class, 'store'])->middleware('throttle:30,1');
    
    // Messagerie & Notifications
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::get('/conversations/{id}', [ConversationController::class, 'show']);
    Route::post('/conversations/{id}/messages', [ConversationController::class, 'sendMessage']);
    Route::post('/conversations/{id}/voice', [ConversationController::class, 'sendVoiceMessage'])->whereNumber('id')->middleware('throttle:10,1');
    Route::delete('/conversations/{id}', [ConversationController::class, 'destroy']);
    Route::post('/conversations/{id}/archive', [ConversationController::class, 'archive'])->whereNumber('id');
    Route::post('/conversations/{id}/restore', [ConversationController::class, 'restore'])->whereNumber('id');
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::post('/notifications/{id}/archive', [NotificationController::class, 'archive'])->whereNumber('id');
    Route::post('/notifications/{id}/restore', [NotificationController::class, 'restore'])->whereNumber('id');
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->whereNumber('id');
    Route::delete('/notifications', [NotificationController::class, 'clear']);

    // --- Nouveaux Modules REEM ---

    // Gestion des Opportunités (Jobs, Stages, etc.)
    Route::post('/opportunities', [OpportunityController::class, 'store']);
    Route::put('/opportunities/{opportunity}', [OpportunityController::class, 'update']);
    Route::delete('/opportunities/{opportunity}', [OpportunityController::class, 'destroy']);

    // Gestion des Cours (Mode Apprentissage)
    Route::post('/courses', [CourseController::class, 'store']);
    Route::put('/courses/{course}', [CourseController::class, 'update']);
    Route::delete('/courses/{course}', [CourseController::class, 'destroy']);

    // Système de REEM Points
    Route::get('/user/points/balance', [UserPointController::class, 'balance']);
    Route::get('/user/points/history', [UserPointController::class, 'history']);

});

// Défi de la semaine
Route::get('/challenge', [\App\Http\Controllers\ChallengeController::class, 'show']);

// Invités des lives
Route::middleware('auth:sanctum')->prefix('lives/{id}/guests')->whereNumber('id')->group(function () {
    Route::get('/', [\App\Http\Controllers\LiveGuestController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\LiveGuestController::class, 'ask']);
    Route::post('/{userId}', [\App\Http\Controllers\LiveGuestController::class, 'accept'])->whereNumber('userId');
    Route::delete('/{userId}', [\App\Http\Controllers\LiveGuestController::class, 'remove'])->whereNumber('userId');
});

// Commentaires vocaux
Route::post('/videos/{id}/voice-comments', [\App\Http\Controllers\VoiceCommentController::class, 'store'])
    ->middleware('auth:sanctum')->whereNumber('id');

// Duo
Route::post('/videos/{id}/duo', [\App\Http\Controllers\DuoController::class, 'store'])
    ->middleware('auth:sanctum')->whereNumber('id');
