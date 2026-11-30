<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Repost;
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

        // Reposts faits par l'utilisateur connecté, sur les vidéos de cette liste
        $ids = [];
        $collect = function ($video) use (&$ids) {
            $ids[] = $video->id;
        };
        if ($videos instanceof AbstractPaginator) {
            $videos->getCollection()->each($collect);
        } elseif ($videos instanceof Collection) {
            $videos->each($collect);
        } elseif ($videos instanceof Model) {
            $collect($videos);
        }
        $repostedIds = ($viewer && $ids)
            ? Repost::where('user_id', $viewer->id)->whereIn('video_id', $ids)->pluck('video_id')->all()
            : [];

        $mark = function ($video) use ($followingIds, $repostedIds) {
            $video->setAttribute('author_is_followed', in_array($video->user_id, $followingIds));
            $video->setAttribute('reposted_by_user', in_array($video->id, $repostedIds));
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
