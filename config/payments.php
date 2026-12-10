<?php

// Économie REEM : pièces, cadeaux, retraits, boutique. Tout se règle ici ou dans .env / Render.
return [
    // Clés PayDunya (tableau de bord PayDunya > Intégrer l'API)
    'paydunya' => [
        'mode' => env('PAYDUNYA_MODE', 'test'), // test | live
        'master_key' => env('PAYDUNYA_MASTER_KEY'),
        'private_key' => env('PAYDUNYA_PRIVATE_KEY'),
        'token' => env('PAYDUNYA_TOKEN'),
        'store_name' => env('PAYDUNYA_STORE_NAME', 'REEM'),
    ],

    // Adresse de l'application web (pour le bouton « Retourner à REEM » après un paiement)
    'front_url' => env('FRONT_URL', 'https://reem-front.pages.dev'),

    // 1 pièce achetée vaut 10 F CFA ; le créateur touche 50 % de la valeur d'un cadeau
    'coin_value_xof' => (int) env('COIN_VALUE_XOF', 10),
    'creator_share' => (float) env('CREATOR_SHARE', 0.5),
    // Part du créateur sur le déblocage d'une saison de série
    'series_share' => (float) env('SERIES_SHARE', 0.7),
    // Commission REEM sur les ventes de la boutique
    'sales_commission' => (float) env('SALES_COMMISSION', 0.10),
    // Jours avant libération automatique de l'argent au vendeur si l'acheteur ne confirme pas
    'order_auto_release_days' => (int) env('ORDER_AUTO_RELEASE_DAYS', 7),

    'min_withdrawal_xof' => (int) env('MIN_WITHDRAWAL_XOF', 1000),
    'withdrawal_fee_percent' => (float) env('WITHDRAWAL_FEE_PERCENT', 0),
    'withdraw_methods' => [
        ['key' => 'orange-money-burkina', 'name' => 'Orange Money'],
        ['key' => 'moov-burkina-faso', 'name' => 'Moov Money'],
    ],

    'packs' => [
        ['key' => 'p50', 'coins' => 50, 'price' => 500],
        ['key' => 'p110', 'coins' => 110, 'price' => 1000],
        ['key' => 'p300', 'coins' => 300, 'price' => 2500],
        ['key' => 'p650', 'coins' => 650, 'price' => 5000],
        ['key' => 'p1400', 'coins' => 1400, 'price' => 10000],
    ],

    'gifts' => [
        ['key' => 'rose', 'name' => 'Rose', 'emoji' => '🌹', 'coins' => 1],
        ['key' => 'applaudir', 'name' => 'Bravo', 'emoji' => '👏', 'coins' => 3],
        ['key' => 'coeur', 'name' => 'Cœur', 'emoji' => '❤️', 'coins' => 5],
        ['key' => 'cafe', 'name' => 'Café', 'emoji' => '☕', 'coins' => 10],
        ['key' => 'feu', 'name' => 'Feu', 'emoji' => '🔥', 'coins' => 20],
        ['key' => 'couronne', 'name' => 'Couronne', 'emoji' => '👑', 'coins' => 50],
        ['key' => 'fusee', 'name' => 'Fusée', 'emoji' => '🚀', 'coins' => 100],
        ['key' => 'lion', 'name' => 'Lion', 'emoji' => '🦁', 'coins' => 300],
    ],
];
