<?php

// Popis voleb: ZADANI.md, kapitola 7.6.
return [

    // Hlavní vypínač. Bez url nebo klíče knihovna nedělá nic.
    'enabled' => env('KLAXON_ENABLED', true),
    'url' => env('KLAXON_URL'),
    'key' => env('KLAXON_KEY'),

    'environment' => env('KLAXON_ENVIRONMENT', env('APP_ENV', 'production')),

    // Prázdné = automaticky: composer.json "version", jinak krátký hash z .git/HEAD.
    'release' => env('KLAXON_RELEASE'),

    // Minimální úroveň logu, která se posílá.
    'level' => env('KLAXON_LEVEL', 'error'),

    // Route pro „šťouchání“ ze serveru – zapne se jen s nastaveným tajemstvím.
    'poke_secret' => env('KLAXON_POKE_SECRET'),

    // Odeslání po odpovědi s pravděpodobností 1:N (0 = vypnuto).
    'lottery' => (int) env('KLAXON_LOTTERY', 100),

    // Posílat jméno a e-mail přihlášeného uživatele (jinak jen ID).
    'send_user_pii' => (bool) env('KLAXON_SEND_USER_PII', false),

    // Třídy výjimek, které se neposílají (navíc k tomu, co nehlásí sám Laravel).
    'ignore_exceptions' => [],

    // Klíče, jejichž hodnoty se nahradí "[Filtered]" (bez ohledu na velikost písmen, i vnořené).
    'scrub_keys' => [
        'password', 'password_confirmation', 'token', '_token', 'secret', 'api_key',
        'authorization', 'cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'session',
    ],

    'spool' => [
        'path' => storage_path('klaxon'),
        'max_files' => 1000,
        'max_bytes' => 20 * 1024 * 1024,
        'max_age_days' => 7,
    ],

    'transport' => [
        'connect_timeout' => 2,
        'timeout' => 5,
        'batch_size' => 100,
    ],

];
