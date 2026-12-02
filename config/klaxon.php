<?php

// Konfigurace knihovny Klaxon. Popis v README.md a v zadání, kapitola 7.6.
return [

    // Hlavní vypínač. Bez url nebo klíče knihovna nedělá nic (žádné posluchače, žádné soubory).
    'enabled' => env('KLAXON_ENABLED', true),

    // Adresa serveru Klaxon, např. https://klaxon.example.cz
    'url' => env('KLAXON_URL'),

    // Serverový klíč projektu (klx_…), najdete ho v Klaxonu v nastavení projektu.
    'key' => env('KLAXON_KEY'),

    'environment' => env('KLAXON_ENVIRONMENT', env('APP_ENV', 'production')),

    // Prázdné = automaticky: pole "version" v composer.json, jinak krátký hash z .git/HEAD.
    'release' => env('KLAXON_RELEASE'),

    // Minimální úroveň logu, která se posílá (debug, info, notice, warning, error, critical, alert, emergency).
    'level' => env('KLAXON_LEVEL', 'warning'),

    // Zachytávat i během testů hostitelské aplikace (APP_ENV=testing). Výchozí ne, aby testy neplnily frontu.
    'capture_in_tests' => env('KLAXON_CAPTURE_IN_TESTS', false),

    // Zachycené chyby jdou do fronty aplikace jako úloha Klaxon\Laravel\Queue\SendEvents (zadání 7.4).
    'queue' => [
        // Spojení fronty; prázdné = výchozí (QUEUE_CONNECTION). „sync“ se nepoužije – chyby počkají v záloze
        // a odešle je scheduler nebo šťouchnutí (síť nikdy v požadavku uživatele).
        'connection' => env('KLAXON_QUEUE_CONNECTION'),
        // Název fronty; prázdné = výchozí fronta, kterou zpracovává worker aplikace. Aplikace bez workeru nastaví
        // vlastní frontu (např. „klaxon“) – zpracuje ji scheduler (klaxon:flush) nebo šťouchnutí ze serveru.
        'name' => env('KLAXON_QUEUE'),
    ],

    // Scheduler: klaxon:flush každou minutu zpracuje vlastní frontu Klaxonu a zálohu, pošle heartbeat (vyžaduje cron).
    'schedule' => env('KLAXON_SCHEDULE', true),

    // Šťouchnutí ze serveru pro aplikace bez cronu i workeru – route se zapne jen s nastaveným tajemstvím.
    'poke_secret' => env('KLAXON_POKE_SECRET'),
    'poke_path' => env('KLAXON_POKE_PATH', '_klaxon/flush'),

    // Posílat jméno a e-mail přihlášeného uživatele (jinak jen ID).
    'send_user_pii' => (bool) env('KLAXON_SEND_USER_PII', false),

    // Třídy výjimek, které se neposílají (navíc k tomu, co nehlásí sám Laravel – dontReport, validace, 404 …).
    'ignore_exceptions' => [
        // App\Exceptions\NecoNeduleziteho::class,
    ],

    // Další klíče, jejichž hodnoty se nahradí "[Filtered]" (bez ohledu na velikost písmen, i vnořené).
    // Vždy se filtrují: password, password_confirmation, token, _token, secret, api_key, authorization,
    // cookie, set-cookie, x-csrf-token, x-xsrf-token, session.
    'scrub_keys' => [
        // 'iban', 'rodne_cislo',
    ],

    // Hlavičky požadavku, které se posílají (cookies a Authorization nikdy).
    'request_headers' => [
        'User-Agent', 'Accept', 'Accept-Language', 'Content-Type', 'Content-Length', 'X-Requested-With', 'X-Livewire', 'Origin',
    ],

    // Stopa před chybou (jako breadcrumbs v Sentry): poslední záznamy logu pod hranicí odesílání, volitelně SQL dotazy.
    'breadcrumbs' => [
        'max' => 30,
        'logs' => true,
        'queries' => env('KLAXON_BREADCRUMBS_QUERIES', false),
    ],

    // Záloha pro chvíle, kdy fronta nejde použít (nedostupná databáze, fronta „sync“), a stav odesílání.
    'fallback' => [
        'path' => storage_path('klaxon'),
        'max_files' => 1000,
        'max_bytes' => 20 * 1024 * 1024,
        'max_age_days' => 7,       // starší události se zahodí (i ve frontě)
    ],

    'transport' => [
        'connect_timeout' => 2,
        'timeout' => 5,
    ],

    // Kořen aplikace pro relativní cesty v rámcích a zjištění release (prázdné = base_path()).
    'base_path' => null,

    'limits' => [
        'message' => 2048,          // bajtů zprávy
        'context_string' => 1024,   // bajtů řetězce v kontextu
        'event' => 200 * 1024,      // bajtů celé události (pak se postupně ořezává)
        'frames' => 50,             // rámců na výjimku
        'context_frames' => 10,     // u kolika nejvyšších rámců aplikace posílat okolní řádky kódu
        'context_lines' => 5,       // kolik řádků nad a pod
    ],

];
