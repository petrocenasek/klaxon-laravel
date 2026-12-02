<?php

namespace Klaxon\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Klaxon\Laravel\Capture\Breadcrumbs;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Support\Fingerprint;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\ReleaseDetector;
use Throwable;

/**
 * Jádro knihovny: rozhodne, jestli se zachytává, a zachycenou chybu předá schránce (Outbox), která ji na konci
 * požadavku, příkazu nebo úlohy vloží do fronty aplikace (úloha SendEvents ji odešle).
 *
 * Nepřekročitelná pravidla (zadání 7.1): nikdy nevyhodit výjimku do aplikace, žádná síť při zachycení,
 * žádná rekurze (chyba knihovny ani chyba při odesílání se nezachytává ani neloguje přes Laravel logger).
 */
final class Klaxon
{
    public const SDK_NAME = 'klaxon-laravel';

    public const VERSION = '0.1.2';

    public const LEVELS = [
        'debug' => 100, 'info' => 200, 'notice' => 250, 'warning' => 300,
        'error' => 400, 'critical' => 500, 'alert' => 550, 'emergency' => 600,
    ];

    private bool $capturing = false;

    /** Probíhá odesílání (úloha SendEvents, klaxon:flush, šťouchnutí) – co se během něj zaloguje, nezachytávat. */
    private int $sending = 0;

    /** @var array<string, mixed>|null */
    private ?array $job = null;

    private bool $releaseResolved = false;

    private ?string $release = null;

    public function __construct(private readonly Application $app) {}

    /** Je knihovna nastavená: zapnutá, s adresou serveru a klíčem (zadání 7.1, bod 5)? */
    public function configured(): bool
    {
        $config = $this->config();

        return filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOL)
            && is_string($config['url'] ?? null) && trim($config['url']) !== ''
            && is_string($config['key'] ?? null) && trim($config['key']) !== '';
    }

    /** Zachytává se? Navíc ne během testů hostitelské aplikace, pokud to konfigurace výslovně nepovolí. */
    public function active(): bool
    {
        if (! $this->configured()) {
            return false;
        }

        return ! $this->app->runningUnitTests() || (bool) ($this->config()['capture_in_tests'] ?? false);
    }

    /** Posluchač MessageLogged: hlášené výjimky (report(), neošetřené) i ruční Log::error(). */
    public function handleLog(MessageLogged $log): void
    {
        if ($this->capturing || $this->sending > 0) {
            return; // rekurze: něco během zachycení nebo odesílání zalogovalo
        }

        $this->capturing = true;

        try {
            $context = is_array($log->context) ? $log->context : [];
            $exception = ($context['exception'] ?? null) instanceof Throwable ? $context['exception'] : null;
            $message = is_string($log->message) ? $log->message : (string) json_encode($log->message);

            if (! $this->reaches((string) $log->level)) {
                if ($this->config()['breadcrumbs']['logs'] ?? true) {
                    $data = $context;
                    unset($data['exception']);
                    $this->app->make(Breadcrumbs::class)->add('log', strtolower((string) $log->level), $message, $data);
                }

                return;
            }

            if ($exception !== null && ($this->ignored($exception) || $this->ownJobFailure($exception))) {
                return;
            }

            $fingerprint = $context['klaxon_fingerprint'] ?? null;

            $this->capture((string) $log->level, $message, $exception, $context, is_string($fingerprint) ? $fingerprint : null);
        } catch (Throwable $error) {
            InternalError::report($error);
        } finally {
            $this->capturing = false;
        }
    }

    /**
     * Předá chybu schránce v paměti – nikdy nesahá na síť. Opakování stejné chyby se jen přičte.
     *
     * @param  array<mixed>  $context
     */
    public function capture(string $level, string $message, ?Throwable $exception = null, array $context = [], ?string $fingerprint = null): void
    {
        $builder = $this->app->make(EventBuilder::class);
        $event = $builder->core($level, $message, $exception, $fingerprint);
        $hash = Fingerprint::compute($event);

        $outbox = $this->app->make(Outbox::class);
        if ($outbox->repeat($hash, (string) $event['occurred_at'])) {
            return;
        }

        $outbox->add($hash, $builder->complete($event, $context));
    }

    /** Odesílání začalo (true) nebo skončilo (false); lze vnořit (šťouchnutí spustí úlohu). */
    public function sending(bool $active): void
    {
        $this->sending = max(0, $this->sending + ($active ? 1 : -1));
    }

    /**
     * Chyba vlastní úlohy, kterou hlásí worker (vypršel čas, překročen počet pokusů). Úloha sama výjimky
     * nevyhazuje; tohle by jinak vytvořilo další úlohu a smyčku.
     */
    public function ownJobFailure(Throwable $exception): bool
    {
        if (($this->job['class'] ?? null) === SendEvents::class) {
            return true;
        }

        $job = property_exists($exception, 'job') ? $exception->job : null;

        try {
            return is_object($job) && method_exists($job, 'resolveName') && $job->resolveName() === SendEvents::class;
        } catch (Throwable) {
            return false;
        }
    }

    public function reaches(string $level): bool
    {
        $minimum = self::LEVELS[strtolower((string) ($this->config()['level'] ?? 'warning'))] ?? self::LEVELS['warning'];

        return (self::LEVELS[strtolower($level)] ?? self::LEVELS['error']) >= $minimum;
    }

    public function ignored(Throwable $exception): bool
    {
        foreach ((array) ($this->config()['ignore_exceptions'] ?? []) as $class) {
            if (is_string($class) && $exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function release(): ?string
    {
        if (! $this->releaseResolved) {
            $basePath = $this->config()['base_path'] ?? null;
            $this->release = ReleaseDetector::detect(
                $this->config()['release'] ?? null,
                is_string($basePath) && $basePath !== '' ? $basePath : $this->app->basePath(),
            );
            $this->releaseResolved = true;
        }

        return $this->release;
    }

    /** @param  array<string, mixed>|null  $job */
    public function setCurrentJob(?array $job): void
    {
        $this->job = $job;
    }

    /** @return array<string, mixed>|null */
    public function currentJob(): ?array
    {
        return $this->job;
    }

    /**
     * Cesty, kterými se fronta Klaxonu zpracovává (zadání 7.4): queue = worker aplikace, schedule = klaxon:flush
     * ze scheduleru, poke = šťouchnutí ze serveru.
     *
     * @return list<string>
     */
    public function modes(): array
    {
        $config = $this->config();
        $modes = [];

        if ($this->app->make(Outbox::class)->queueUsable()) {
            $modes[] = 'queue';
        }

        if ($config['schedule'] ?? true) {
            $modes[] = 'schedule';
        }

        if (is_string($config['poke_secret'] ?? null) && $config['poke_secret'] !== '') {
            $modes[] = 'poke';
        }

        return $modes;
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        $config = $this->app->make('config')->get('klaxon');

        return is_array($config) ? $config : [];
    }
}
