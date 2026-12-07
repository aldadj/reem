<?php

return [
    // Clé gratuite : https://devportal.jamendo.com  (JAMENDO_CLIENT_ID dans .env, jamais dans l'application)
    'jamendo_client_id' => env('JAMENDO_CLIENT_ID'),

    // Hôtes autorisés pour télécharger un fichier audio (aucune plateforme de streaming : Spotify, YouTube, Deezer...)
    'allowed_audio_hosts' => ['jamendo.com', 'cloudinary.com'],

    // Licences Creative Commons acceptées à l'import. Par défaut : pas de « NonCommercial » (NC) ni de « NoDerivatives » (ND),
    // car une musique ajoutée à une vidéo REEM est une œuvre dérivée diffusée publiquement.
    'allow_noncommercial' => (bool) env('MUSIC_ALLOW_NC', false),
    'allow_noderivatives' => (bool) env('MUSIC_ALLOW_ND', false),

    // Durée de validité d'un lien audio signé (minutes)
    'signed_url_minutes' => 20,

    // Si true, le territoire du visiteur (en-tête CF-IPCountry de Cloudflare, quand il existe) est contrôlé
    'enforce_territory' => (bool) env('MUSIC_ENFORCE_TERRITORY', true),

    // Durées d'extrait proposées (secondes)
    'clip_lengths' => [15, 30, 60],
];
