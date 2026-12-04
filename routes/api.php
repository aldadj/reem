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


/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// --- ROUTES PUBLIQUES ---
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/google-login', [AuthController::class, 'googleLogin']);

// Vidéos & Social
Route::get('/videos', [VideoController::class, 'index']);
Route::get('/music', [MusicController::class, 'index'])->middleware('throttle:60,1');
Route::get('/music/{id}/audio', [MusicController::class, 'audio'])->whereNumber('id')->middleware('throttle:60,1');
Route::get('/videos/for-you', [VideoController::class, 'forYou']);
Route::post('/videos/{id}/view', [VideoController::class, 'recordView'])->whereNumber('id')->middleware('throttle:120,1');
Route::get('/videos/{id}/comments', [CommentController::class, 'index']);
// whereNumber : évite que "/users/following" soit pris pour un identifiant
Route::get('/users/{id}', [UserController::class, 'show'])->whereNumber('id');
Route::get('/users/{id}/videos', [VideoController::class, 'userVideosById'])->whereNumber('id');
Route::get('/users/{id}/reposted-videos', [VideoController::class, 'repostedVideosById'])->whereNumber('id');
Route::get('/videos/{id}', [VideoController::class, 'show'])->whereNumber('id');
Route::get('/search', [SearchController::class, 'index'])->middleware('throttle:60,1');
Route::get('/search/suggestions', [SearchController::class, 'suggestions'])->middleware('throttle:60,1');

// Consultation des Opportunités et des Cours
Route::get('/opportunities', [OpportunityController::class, 'index']);
Route::get('/opportunities/{opportunity}', [OpportunityController::class, 'show']);
Route::get('/courses', [CourseController::class, 'index']);
Route::get('/courses/{course}', [CourseController::class, 'show']);


// --- ROUTES PROTÉGÉES (Sanctum) ---
Route::middleware('auth:sanctum')->group(function () {
    Route::delete('/comments/{id}', [CommentController::class, 'destroy'])->whereNumber('id');
    Route::delete('/messages/{id}', [ConversationController::class, 'destroyMessage'])->whereNumber('id');
    Route::post('/messages/{id}/reactions', [ConversationController::class, 'react'])->whereNumber('id');

    Route::get('/stories', [StoryController::class, 'index']);
    Route::get('/stories/active', [StoryController::class, 'active']);
    Route::get('/stories/user/{userId}', [StoryController::class, 'forUser'])->whereNumber('userId');
    Route::post('/stories', [StoryController::class, 'store'])->middleware('throttle:30,60');
    Route::delete('/stories/{id}', [StoryController::class, 'destroy'])->whereNumber('id');
    Route::post('/stories/{id}/view', [StoryController::class, 'view'])->whereNumber('id');
    Route::get('/stories/{id}/viewers', [StoryController::class, 'viewers'])->whereNumber('id');
    // Gestion Profil
    Route::get('/user', function (Request $request) { return $request->user(); });
    Route::post('/user/profile-photo', [AuthController::class, 'updateProfile']);
    Route::put('/user/info', [AuthController::class, 'updateProfileInfo']);
    Route::delete('/user/photo', [AuthController::class, 'deleteProfilePhoto']);
    Route::put('/user/password', [AuthController::class, 'changePassword']);
    Route::delete('/user', [AuthController::class, 'deleteAccount']);
    Route::get('/users/search', [UserController::class, 'search']);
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
    Route::post('/videos', [VideoController::class, 'store']);
    Route::delete('/videos/{id}', [VideoController::class, 'destroy']);
    Route::post('/videos/{id}/like', [VideoController::class, 'toggleLike']);
    Route::post('/videos/{id}/pin', [VideoController::class, 'togglePin']);
    Route::post('/videos/{id}/report', [VideoController::class, 'report'])->middleware('throttle:20,1');
    Route::post('/comments/{id}/like', [CommentController::class, 'toggleLike']);
    Route::post('/videos/{id}/favorite', [VideoController::class, 'toggleFavorite']);
    Route::post('/videos/{id}/repost', [VideoController::class, 'toggleRepost'])->whereNumber('id');
    Route::post('/videos/{videoId}/comments', [CommentController::class, 'store']);
    
    // Messagerie & Notifications
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::get('/conversations/{id}', [ConversationController::class, 'show']);
    Route::post('/conversations/{id}/messages', [ConversationController::class, 'sendMessage']);
    Route::delete('/conversations/{id}', [ConversationController::class, 'destroy']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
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
