<?php

namespace Klaxon\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\ServiceProvider;
use Klaxon\Laravel\Capture\Breadcrumbs;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Capture\FrameCollector;
use Klaxon\Laravel\Console\FlushCommand;
use Klaxon\Laravel\Console\InstallCommand;
use Klaxon\Laravel\Console\StatusCommand;
use Klaxon\Laravel\Console\TestCommand;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Spool\StateStore;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\Scrubber;
use Klaxon\Laravel\Support\Text;
use Klaxon\Laravel\Transport\Flusher;
use Klaxon\Laravel\Transport\Heartbeat;
use Klaxon\Laravel\Transport\Lottery;
use Klaxon\Laravel\Transport\Transport;
use Throwable;

class KlaxonServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/klaxon.php', 'klaxon');

        $this->app->singleton(Klaxon::class, fn (Application $app) => new Klaxon($app));

        $this->app->singleton(Scrubber::class, fn () => new Scrubber((array) config('klaxon.scrub_keys', [])));

        $this->app->singleton(Breadcrumbs::class, fn (Application $app) => new Breadcrumbs(
            $app->make(Scrubber::class),
            (int) config('klaxon.breadcrumbs.max', 30),
        ));

        $this->app->singleton(StateStore::class, fn () => new StateStore(
            rtrim((string) config('klaxon.spool.path'), '/\\').DIRECTORY_SEPARATOR.'state.json',
        ));

        $this->app->singleton(Spool::class, fn (Application $app) => new Spool(
            (string) config('klaxon.spool.path'),
            (int) config('klaxon.spool.max_files', 1000),
            (int) config('klaxon.spool.max_bytes', 20 * 1024 * 1024),
            $app->make(StateStore::class),
        ));

        $this->app->singleton(EventBuilder::class, fn (Application $app) => new EventBuilder(
            $app,
            $app->make(Klaxon::class),
            $app->make(Scrubber::class),
            $app->make(Breadcrumbs::class),
            new FrameCollector(
                (string) (config('klaxon.base_path') ?: $app->basePath()),
                maxFrames: (int) config('klaxon.limits.frames', 50),
                contextFrames: (int) config('klaxon.limits.context_frames', 10),
                contextLines: (int) config('klaxon.limits.context_lines', 5),
            ),
            (array) config('klaxon', []),
        ));

        $this->app->bind(Transport::class, fn (Application $app) => new Transport(
            $app->make(HttpFactory::class),
            (string) config('klaxon.url'),
            (string) config('klaxon.key'),
            (float) config('klaxon.transport.connect_timeout', 2),
            (float) config('klaxon.transport.timeout', 5),
        ));

        $this->app->bind(Heartbeat::class, fn (Application $app) => new Heartbeat(
            $app->make(Klaxon::class),
            $app->make(Spool::class),
            $app->make(StateStore::class),
            $app->make(EventBuilder::class),
        ));

        $this->app->bind(Flusher::class, fn (Application $app) => new Flusher(
            $app->make(Klaxon::class),
            $app->make(Spool::class),
            $app->make(StateStore::class),
            $app->make(Transport::class),
            $app->make(Heartbeat::class),
            (int) config('klaxon.transport.batch_size', 100),
            (int) config('klaxon.spool.max_age_days', 7),
        ));

        $this->app->bind(Lottery::class, fn (Application $app) => new Lottery(
            $app->make(Klaxon::class),
            $app->make(Spool::class),
            $app->make(Flusher::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/klaxon.php' => config_path('klaxon.php')], 'klaxon-config');

            $this->commands([InstallCommand::class, TestCommand::class, FlushCommand::class, StatusCommand::class]);
        }

        // Cokoli selže při startu knihovny, aplikace jede dál bez ní (zadání 7.1).
        try {
            $this->bootCapture();
        } catch (Throwable $error) {
            InternalError::report($error);
        }
    }

    private function bootCapture(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/klaxon.php');

        $klaxon = $this->app->make(Klaxon::class);

        if ($klaxon->configured() && config('klaxon.schedule', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('klaxon:flush')->everyMinute();
            });
        }

        // Vypnutá knihovna, chybějící klíč nebo testy hostitelské aplikace: žádné posluchače, nulová režie.
        if (! $klaxon->active()) {
            return;
        }

        $events = $this->app->make('events');
        $app = $this->app;

        $events->listen(MessageLogged::class, function (MessageLogged $log) use ($klaxon): void {
            $klaxon->handleLog($log);
        });

        // Kontext fronty: třída jobu, fronta, pokus; stopa před chybou se maže s každým jobem.
        $events->listen(JobProcessing::class, function (JobProcessing $event) use ($klaxon, $app): void {
            try {
                $app->make(Breadcrumbs::class)->clear();
                $klaxon->setCurrentJob([
                    'class' => Text::limit((string) $event->job->resolveName(), 255),
                    'queue' => $event->job->getQueue(),
                    'connection' => $event->connectionName,
                    'attempt' => $event->job->attempts(),
                ]);
            } catch (Throwable) {
                $klaxon->setCurrentJob(null);
            }
        });

        // Job skončil úspěchem. Po neúspěchu kontext zůstává – worker výjimku hlásí až po události jobu.
        $events->listen(JobProcessed::class, function () use ($klaxon, $app): void {
            $klaxon->setCurrentJob(null);
            $app->make(Spool::class)->flushPending();
        });

        $events->listen(Looping::class, function () use ($klaxon, $app): void {
            $klaxon->setCurrentJob(null);
            $app->make(Breadcrumbs::class)->clear();
            $app->make(Spool::class)->flushPending();
        });

        $events->listen(RequestHandled::class, fn () => $app->make(Breadcrumbs::class)->clear());

        // Opakování nasčítaná v paměti se zapíšou nejpozději na konci požadavku nebo příkazu.
        $this->app->terminating(function () use ($app): void {
            $app->make(Spool::class)->flushPending();
        });

        if (config('klaxon.breadcrumbs.queries', false)) {
            $events->listen(QueryExecuted::class, function (QueryExecuted $query) use ($app): void {
                try {
                    $app->make(Breadcrumbs::class)->add('query', 'info', $query->sql, [
                        'time_ms' => $query->time,
                        'connection' => $query->connectionName,
                    ]);
                } catch (Throwable) {
                    // stopa je jen doplněk
                }
            });
        }

        if (! $this->app->runningInConsole()) {
            $this->app->terminating(function () use ($app): void {
                $app->make(Lottery::class)->run();
            });
        }
    }
}
