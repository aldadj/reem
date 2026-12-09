<?php

// Lives REEM : LiveKit (https://livekit.io) — créer un projet gratuit puis renseigner ces 3 variables dans .env / Render
return [
    'url' => env('LIVEKIT_URL'),            // ex : wss://reem-xxxx.livekit.cloud
    'api_key' => env('LIVEKIT_API_KEY'),
    'api_secret' => env('LIVEKIT_API_SECRET'),
];
