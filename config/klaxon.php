<?php

// Klaxon library configuration. Described in README.md and in the spec, chapter 7.6.
return [

    // Main switch. Without url or key the library does nothing (no listeners, no files).
    'enabled' => env('KLAXON_ENABLED', true),

    // Klaxon server address, e.g. https://klaxon.example.cz
    'url' => env('KLAXON_URL'),

    // Project server key (klx_…), found in Klaxon in the project settings.
    'key' => env('KLAXON_KEY'),

    'environment' => env('KLAXON_ENVIRONMENT', env('APP_ENV', 'production')),

    // Empty = automatic: the "version" field in composer.json, otherwise a short hash from .git/HEAD.
    'release' => env('KLAXON_RELEASE'),

    // Minimum log level that is sent (debug, info, notice, warning, error, critical, alert, emergency).
    'level' => env('KLAXON_LEVEL', 'warning'),

    // Capture even in the host application's tests (APP_ENV=testing). Off by default so tests do not fill the queue.
    'capture_in_tests' => env('KLAXON_CAPTURE_IN_TESTS', false),

    // Captured errors go to the application queue as the job Klaxon\Laravel\Queue\SendEvents (spec 7.4).
    'queue' => [
        // Queue connection; empty = default (QUEUE_CONNECTION). "sync" is never used - errors wait in the fallback
        // and the scheduler or a poke sends them (never any network in the user's request).
        'connection' => env('KLAXON_QUEUE_CONNECTION'),
        // Queue name; empty = the default queue processed by the application's worker. An application without a worker
        // sets its own queue (e.g. "klaxon") - the scheduler (klaxon:flush) or a poke from the server processes it.
        'name' => env('KLAXON_QUEUE'),
    ],

    // Scheduler: klaxon:flush processes the Klaxon queue and the fallback, sends a heartbeat (needs cron).
    'schedule' => env('KLAXON_SCHEDULE', true),

    // Minutes between klaxon:flush runs from the scheduler (1-60). Errors then wait up to this long; a value that
    // divides 60 (2, 3, 5, 10, 15, 30) keeps an even step.
    'flush_interval' => env('KLAXON_FLUSH_INTERVAL', 1),

    // Minutes between heartbeats (1-1440). From the scheduler a heartbeat goes no more often than klaxon:flush runs.
    // Keep it shorter than the silence limit of the project in Klaxon, otherwise the project looks silent.
    'heartbeat_interval' => env('KLAXON_HEARTBEAT_INTERVAL', 5),

    // Poke from the server for applications without cron and worker - the route is enabled only with a secret set.
    'poke_secret' => env('KLAXON_POKE_SECRET'),
    'poke_path' => env('KLAXON_POKE_PATH', '_klaxon/flush'),

    // Status report: what runs in the application and in what state - versions, packages, disk, memory, checks
    // (protocol ch. 7). Sent by klaxon:flush from the scheduler or by a poke; never during a user's request.
    // Missing keys fall back to these defaults (also with an older published config).
    'report' => [
        'enabled' => env('KLAXON_REPORT', true),
        // Minutes between reports (5-10080). Empty = the interval from the project settings in Klaxon, otherwise 60.
        'interval' => env('KLAXON_REPORT_INTERVAL'),
        // Composer and npm packages - private ones are marked, the server never sends their names anywhere.
        'packages' => true,
        // package-lock.json (lockfileVersion 2 or 3); null = base_path('package-lock.json'). Missing file = no npm.
        'npm_lock' => null,
        // Checks that connect to the database, cache, Redis and queue, and write to storage/. false = only versions,
        // resources and packages.
        'checks' => true,
    ],

    // Send the name and e-mail of the logged-in user (otherwise only the ID).
    'send_user_pii' => (bool) env('KLAXON_SEND_USER_PII', false),

    // Exception classes not sent (besides what Laravel itself does not report - dontReport, validation, 404 ...).
    'ignore_exceptions' => [
        // App\Exceptions\SomethingUnimportant::class,
    ],

    // Additional keys whose values are replaced with "[Filtered]" (case-insensitive, nested too).
    // Always filtered: password, password_confirmation, token, _token, secret, api_key, authorization,
    // cookie, set-cookie, x-csrf-token, x-xsrf-token, session.
    'scrub_keys' => [
        // 'iban', 'rodne_cislo',
    ],

    // Request headers that are sent (never cookies or Authorization).
    'request_headers' => [
        'User-Agent', 'Accept', 'Accept-Language', 'Content-Type', 'Content-Length', 'X-Requested-With', 'X-Livewire', 'Origin',
    ],

    // Breadcrumbs before the error (as in Sentry): latest log records below the sending level, optionally SQL queries.
    'breadcrumbs' => [
        'max' => 30,
        'logs' => true,
        'queries' => env('KLAXON_BREADCRUMBS_QUERIES', false),
    ],

    // Fallback for when the queue cannot be used (database unavailable, "sync" queue), and the sending state.
    'fallback' => [
        'path' => storage_path('klaxon'),
        'max_files' => 1000,
        'max_bytes' => 20 * 1024 * 1024,
        'max_age_days' => 7,       // older events are discarded (in the queue too)
    ],

    'transport' => [
        'connect_timeout' => 2,
        'timeout' => 5,
    ],

    // Application root for relative paths in frames and for release detection (empty = base_path()).
    'base_path' => null,

    'limits' => [
        'message' => 2048,          // bytes of the message
        'context_string' => 1024,   // bytes of a string in the context
        'event' => 200 * 1024,      // bytes of the whole event (then it is trimmed step by step)
        'frames' => 50,             // frames per exception
        'context_frames' => 10,     // for how many top application frames to send surrounding code lines
        'context_lines' => 5,       // how many lines above and below
    ],

];
