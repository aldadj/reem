<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;

trait AnnotatesVideos
{
    /**
     * Ajoute `author_is_followed` à chaque vidéo : l'utilisateur connecté suit-il son auteur ?
     * (sert au petit « + » sur la photo de l'auteur dans le fil)
     */
    protected function annotateFollowState($videos, $viewer): void
    {
        $followingIds = $viewer ? $viewer->following()->pluck('users.id')->all() : [];

        $mark = function ($video) use ($followingIds) {
            $video->setAttribute('author_is_followed', in_array($video->user_id, $followingIds));
        };

        if ($videos instanceof AbstractPaginator) {
            $videos->getCollection()->each($mark);
        } elseif ($videos instanceof Collection) {
            $videos->each($mark);
        } elseif ($videos instanceof Model) {
            $mark($videos);
        }
    }
}
