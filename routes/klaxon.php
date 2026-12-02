<?php

use Illuminate\Support\Facades\Route;
use Klaxon\Laravel\Http\PokeController;

// Poke from the server - only with KLAXON_POKE_SECRET set. Deliberately outside the "web" group (no session or CSRF).
$secret = config('klaxon.poke_secret');

if (is_string($secret) && $secret !== '') {
    Route::post((string) config('klaxon.poke_path', '_klaxon/flush'), PokeController::class)->name('klaxon.flush');
}
