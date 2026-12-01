<?php

namespace Klaxon\Laravel;

use Illuminate\Support\ServiceProvider;

class KlaxonServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/klaxon.php', 'klaxon');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/klaxon.php' => config_path('klaxon.php'),
            ], 'klaxon-config');
        }

        // Zachytávání, lokální fronta a odesílání: viz ZADANI.md, kapitola 7.
    }
}
