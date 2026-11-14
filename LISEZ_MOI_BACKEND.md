# Backend Reem : quoi copier et où

Les fichiers de ce dossier reprennent **ton code réel** (archive `app.zip`). Copie-les au
même emplacement dans ton projet Laravel, en remplaçant les anciens.

| Fichier | Action |
|---|---|
| `app/Models/Comment.php` | remplacer (ajoute `parent_id`, `replies()`, `likes()`) |
| `app/Models/CommentLike.php` | **nouveau** |
| `app/Models/Video.php` | remplacer (ajoute `pinned_at`) |
| `app/Http/Controllers/CommentController.php` | remplacer (réponses, likes de commentaires) |
| `app/Http/Controllers/VideoController.php` | remplacer (épinglage, likes visibles) |
| `app/Http/Controllers/Api/UserController.php` | remplacer (`is_following` fiable) |
| `database/migrations/2026_11_14_000001_add_pin_replies_and_comment_likes.php` | **nouveau** |

## Routes à ajouter dans `routes/api.php`

(Ce fichier n'était pas dans l'archive : je n'y ai pas touché. Ajoute seulement ces deux
lignes, dans le même groupe que tes routes `/videos/{id}/like` et `/videos/{id}/favorite`,
c'est-à-dire celles protégées par `auth:sanctum`.)

```php
Route::post('/videos/{id}/pin', [VideoController::class, 'togglePin']);
Route::post('/comments/{id}/like', [CommentController::class, 'toggleLike']);
```

Tes routes existantes `GET /videos/{videoId}/comments` et `POST /videos/{videoId}/comments`
restent identiques : le contrôleur gère maintenant `parent_id` et les likes.

## Déploiement

1. `php artisan migrate` (sur Render, lance-le dans ton script de déploiement ou dans le shell).
2. Redéploie le backend.

## Ce qui a changé et pourquoi

- **Likes / favoris qui disparaissaient.** `index()` et `userVideosById()` utilisaient
  `$request->user()`. Sur une route sans `auth:sanctum`, cela donne `null` même avec un
  token : `liked_by_user` n'était jamais calculé. Ils utilisent maintenant
  `$request->user('sanctum')`, qui marche dans les deux cas.
- **Abonnés.** `GET /users/{id}` renvoyait déjà `followers_count` calculé en direct : le
  nombre qui ne bougeait pas venait de l'app, qui ne rechargeait pas le profil. C'est
  corrigé côté Flutter. J'ai seulement fiabilisé `is_following` (même `user('sanctum')`).
- **Épingler.** Nouvelle colonne `videos.pinned_at`. `POST /videos/{id}/pin` épingle ou
  désépingle (3 maximum, erreur 422 sinon). `userVideos()` et `userVideosById()` renvoient
  les vidéos épinglées en premier.
- **Commentaires.** Nouvelle colonne `comments.parent_id` (réponses, un seul niveau) et
  table `comment_likes`. La liste renvoie, pour chaque commentaire principal, ses
  `replies`, `likes_count` et `liked_by_user`. Répondre à une réponse la rattache au
  commentaire principal. L'auteur du commentaire reçoit une notification de type
  `comment`.
- La liste des commentaires ne renvoie plus l'e-mail des auteurs (seulement `id`, `name`
  et `profile_photo_path`).
