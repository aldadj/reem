<?php

namespace App\Console\Commands;

use App\Models\MusicGenre;
use App\Services\JamendoCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Importe dans la base de REEM un catalogue Jamendo (Creative Commons) AVEC sa licence enregistrée.
 *   php artisan music:sync-jamendo            (populaires + une passe par genre)
 *   php artisan music:sync-jamendo --limit=100
 *
 * Par défaut, les licences « NonCommercial » et « NoDerivatives » sont REFUSÉES (voir config/music.php).
 * Jamendo reste soumis à ses propres conditions : vérifie-les pour un usage commercial.
 */
class SyncJamendo extends Command
{
    protected $signature = 'music:sync-jamendo {--limit=60 : morceaux par requête (max 200)} {--genre= : un seul genre (slug)}';
    protected $description = 'Importe des morceaux Jamendo sous licence Creative Commons dans REEM MUSIC';

    public function handle(JamendoCatalog $catalog): int
    {
        $clientId = config('music.jamendo_client_id');
        if (!$clientId) {
            $this->error('JAMENDO_CLIENT_ID manquant dans .env');
            return self::FAILURE;
        }
        $limit = max(10, min((int) $this->option('limit'), 200));

        $queries = [['label' => 'populaires', 'genre' => null, 'params' => ['order' => 'popularity_month']]];
        $genres = MusicGenre::where('is_active', true)->when($this->option('genre'), fn ($q, $s) => $q->where('slug', $s))->get();
        foreach ($genres as $g) {
            if (!$g->jamendo_tags) {
                continue;
            }
            $queries[] = ['label' => $g->name, 'genre' => $g, 'params' => ['order' => 'popularity_month', 'fuzzytags' => str_replace(',', '+', $g->jamendo_tags)]];
        }
        if ($this->option('genre')) {
            array_shift($queries);
        }

        $imported = 0;
        $skipped = 0;
        foreach ($queries as $q) {
            $r = Http::timeout(30)->acceptJson()->get('https://api.jamendo.com/v3.0/tracks/', array_merge([
                'client_id' => $clientId, 'format' => 'json', 'limit' => $limit, 'audioformat' => 'mp32',
                'imagesize' => 300, 'audiodlallowed' => 'true', 'include' => 'musicinfo',
            ], $q['params']));
            if (!$r->ok()) {
                $this->warn("{$q['label']} : réponse {$r->status()}");
                continue;
            }
            foreach ($r->json('results') ?? [] as $t) {
                if ($catalog->import($t, $q['genre'])) {
                    $imported++;
                } else {
                    $skipped++;
                }
            }
            $this->line("{$q['label']} : ok");
        }

        Cache::flush(); // les listes en cache sont recalculées
        $this->info("Importés / mis à jour : {$imported} · ignorés (licence ou données) : {$skipped}");
        return self::SUCCESS;
    }
}
