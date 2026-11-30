<?php

namespace App\Console\Commands;

use App\Http\Controllers\StoryController;
use App\Models\Story;
use Illuminate\Console\Command;

class PurgeExpiredStories extends Command
{
    protected $signature = 'stories:purge';

    protected $description = 'Supprime les stories de plus de 24 h (base de données et fichiers)';

    public function handle(): int
    {
        $count = 0;

        Story::where('expires_at', '<=', now())->chunkById(100, function ($stories) use (&$count) {
            foreach ($stories as $story) {
                StoryController::forgetMedia($story);
                $story->delete();
                $count++;
            }
        });

        $this->info("{$count} story(ies) supprimée(s).");

        return self::SUCCESS;
    }
}
