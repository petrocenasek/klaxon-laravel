<?php

namespace Klaxon\Laravel;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\ServiceProvider;
use Klaxon\Laravel\Capture\Breadcrumbs;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Capture\FrameCollector;
use Klaxon\Laravel\Console\FlushCommand;
use Klaxon\Laravel\Console\InstallCommand;
use Klaxon\Laravel\Console\ReportCommand;
use Klaxon\Laravel\Console\StatusCommand;
use Klaxon\Laravel\Console\TestCommand;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Report\Packages\ComposerPackages;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\Intervals;
use Klaxon\Laravel\Support\Scrubber;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;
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
            rtrim((string) config('klaxon.fallback.path'), '/\\').DIRECTORY_SEPARATOR.'state.json',
        ));

        $this->app->singleton(Fallback::class, fn (Application $app) => new Fallback(
            (string) config('klaxon.fallback.path'),
            $app->make(StateStore::class),
            (int) config('klaxon.fallback.max_files', 1000),
            (int) config('klaxon.fallback.max_bytes', 20 * 1024 * 1024),
        ));

        $this->app->singleton(Outbox::class, fn (Application $app) => new Outbox($app, $app->make(Fallback::class)));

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

        // Found through Composer's InstalledVersions - vendor/ need not lie in base_path() (monorepo).
        $this->app->bind(ComposerPackages::class, fn () => ComposerPackages::fromInstalledVersions());

        $this->app->bind(Transport::class, fn (Application $app) => new Transport(
            $app->make(HttpFactory::class),
            (string) config('klaxon.url'),
            (string) config('klaxon.key'),
            (float) config('klaxon.transport.connect_timeout', 2),
            (float) config('klaxon.transport.timeout', 5),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/klaxon.php' => config_path('klaxon.php')], 'klaxon-config');

            $this->commands([InstallCommand::class, TestCommand::class, FlushCommand::class, StatusCommand::class, ReportCommand::class]);
        }

        // Whatever fails while the library boots, the application carries on without it (spec 7.1).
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

        // The scheduler processes Klaxon's own queue and the fallback - for applications with cron but no worker.
        // Every KLAXON_FLUSH_INTERVAL minutes (default every minute).
        if ($klaxon->configured() && config('klaxon.schedule', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('klaxon:flush')->cron(Intervals::flushCron());
            });
        }

        // Library disabled, key missing or host application tests: no listeners, zero overhead.
        if (! $klaxon->active()) {
            return;
        }

        $events = $this->app->make('events');
        $app = $this->app;
        $flush = static function () use ($app): void {
            $app->make(Outbox::class)->flush();
        };

        $events->listen(MessageLogged::class, function (MessageLogged $log) use ($klaxon): void {
            $klaxon->handleLog($log);
        });

        // Queue context: job class, queue, attempt; the breadcrumbs are cleared with every job.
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

        // Job succeeded: context cleared, captured errors go to the queue. After a failure the context stays - the
        // worker reports the exception only after the job event; Looping or the end of the process queues it then.
        $events->listen(JobProcessed::class, function () use ($klaxon, $flush): void {
            $klaxon->setCurrentJob(null);
            $flush();
        });

        $events->listen(JobFailed::class, fn () => $flush());

        $events->listen(Looping::class, function () use ($klaxon, $app, $flush): void {
            $klaxon->setCurrentJob(null);
            $app->make(Breadcrumbs::class)->clear();
            $flush();
        });

        $events->listen(CommandFinished::class, fn () => $flush());

        $events->listen(RequestHandled::class, fn () => $app->make(Breadcrumbs::class)->clear());

        // Captured errors are queued at the end of the request or command - after the response, outside transactions.
        $this->app->terminating($flush);

        if (config('klaxon.breadcrumbs.queries', false)) {
            $events->listen(QueryExecuted::class, function (QueryExecuted $query) use ($app): void {
                try {
                    $app->make(Breadcrumbs::class)->add('query', 'info', $query->sql, [
                        'time_ms' => $query->time,
                        'connection' => $query->connectionName,
                    ]);
                } catch (Throwable) {
                    // breadcrumbs are only an extra
                }
            });
        }
    }
}
