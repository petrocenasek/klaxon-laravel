<?php

use Illuminate\Support\Facades\Route;
use Klaxon\Laravel\Http\PokeController;

// Šťouchnutí ze serveru – jen s nastaveným KLAXON_POKE_SECRET. Záměrně mimo skupinu „web“ (bez session a CSRF).
$secret = config('klaxon.poke_secret');

if (is_string($secret) && $secret !== '') {
    Route::post((string) config('klaxon.poke_path', '_klaxon/flush'), PokeController::class)->name('klaxon.flush');
}
