<?php

// Économie REEM : pièces, cadeaux, retraits, boutique. Tout se règle ici ou dans .env / Render.
return [
    // Paiement MANUEL par Orange Money / Moov Money (aucun papier d'entreprise nécessaire).
    // Les clients envoient l'argent à ces numéros, puis tu valides dans l'app (Mes pièces > Administration).
    // Réglages dans .env / Render :
    //   PAY_NUMBER_1=76228622   PAY_NUMBER_1_OPERATOR="Orange Money"
    //   PAY_NUMBER_2=71237267   PAY_NUMBER_2_OPERATOR="Moov Money"
    //   PAY_ACCOUNT_NAME="Ton nom tel qu'il apparaît sur Orange/Moov Money"
    //   ADMIN_EMAILS=ton@email.com   (séparés par des virgules : seuls ces comptes valident les paiements)
    'receive_numbers' => array_values(array_filter([
        ['number' => env('PAY_NUMBER_1', '76228622'), 'operator' => env('PAY_NUMBER_1_OPERATOR', 'Mobile Money')],
        ['number' => env('PAY_NUMBER_2', '71237267'), 'operator' => env('PAY_NUMBER_2_OPERATOR', 'Mobile Money')],
    ], fn ($n) => !empty($n['number']))),
    'account_name' => env('PAY_ACCOUNT_NAME', ''),
    'admin_emails' => array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) env('ADMIN_EMAILS', ''))))),

    // Sécurité des achats : demandes ouvertes en même temps, et plafond d'achat par jour et par personne
    'max_open_payments' => (int) env('MAX_OPEN_PAYMENTS', 3),
    'daily_purchase_cap_xof' => (int) env('DAILY_PURCHASE_CAP_XOF', 50000),
    'payment_expire_hours' => (int) env('PAYMENT_EXPIRE_HOURS', 48),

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
