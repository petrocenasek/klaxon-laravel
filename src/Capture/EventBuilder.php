<?php

namespace Klaxon\Laravel\Capture;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Support\Normalizer;
use Klaxon\Laravel\Support\Scrubber;
use Klaxon\Laravel\Support\Text;
use Klaxon\Laravel\Support\Uuid7;
use Throwable;

/**
 * Sestaví událost podle protokolu 2.1 (zadání 7.2). Ve dvou krocích: levný základ, ze kterého se počítá otisk
 * (stačí ke sloučení opakování), a drahé doplnění (okolní řádky kódu, požadavek, uživatel …) jen pro nový soubor.
 */
final class EventBuilder
{
    /** Klíče kontextu logu, které knihovna zpracuje sama a do „context“ je neposílá. */
    private const RESERVED_CONTEXT = ['exception', 'klaxon_fingerprint', 'userId'];

    /** Příkazy, jejichž argumentem je kód – argumenty se neposílají vůbec. */
    private const CODE_COMMANDS = ['tinker'];

    /** @param  array<string, mixed>  $config  konfigurace klaxon.* */
    public function __construct(
        private readonly Application $app,
        private readonly Klaxon $klaxon,
        private readonly Scrubber $scrubber,
        private readonly Breadcrumbs $breadcrumbs,
        private readonly FrameCollector $frames,
        private readonly array $config,
    ) {}

    /** @return array<string, mixed> */
    public function core(string $level, string $message, ?Throwable $exception, ?string $fingerprint = null): array
    {
        $now = microtime(true);
        $time = Text::isoTime($now);

        if ($message === '' && $exception !== null) {
            $message = $exception->getMessage();
        }

        $event = [
            'event_id' => Uuid7::generate($now),
            'occurred_at' => $time,
            'first_occurred_at' => $time,
            'count' => 1,
            'level' => strtolower($level),
            'environment' => Text::limit((string) ($this->config['environment'] ?? 'production'), 64),
            'release' => $this->klaxon->release(),
            'platform' => 'php',
            'fingerprint' => $fingerprint !== null && $fingerprint !== '' ? Text::limit($fingerprint, 255) : null,
            'message' => Text::limit($message, (int) ($this->config['limits']['message'] ?? 2048)),
        ];

        if ($exception !== null) {
            $event['exception'] = $this->frames->chain($exception);
        }

        return $event;
    }

    /**
     * @param  array<string, mixed>  $event  výsledek core()
     * @param  array<mixed>  $logContext
     * @return array<string, mixed>
     */
    public function complete(array $event, array $logContext = []): array
    {
        if (isset($event['exception'])) {
            $event['exception'] = $this->safely(fn () => $this->frames->withCodeContext($event['exception']), $event['exception']);
        }

        $tags = [];

        $httpRequest = $this->safely(fn () => $this->httpRequest());
        if ($httpRequest !== null) {
            $request = $this->safely(function () use ($httpRequest, &$tags): array {
                return $this->request($httpRequest, $tags);
            });
            if ($request !== null) {
                $event['request'] = $request;
            }
        } else {
            $console = $this->safely(fn () => $this->console());
            if ($console !== null) {
                $event['console'] = $console;
            }
        }

        $user = $this->safely(fn () => $this->user($logContext));
        if ($user !== null) {
            $event['user'] = $user;
        }

        $job = $this->klaxon->currentJob();
        if ($job !== null) {
            $event['job'] = $job;
            $tags['queue.job'] = (string) ($job['class'] ?? '');
        }

        $tags = $this->scrubber->scrub(array_filter(
            array_map(fn ($value) => Text::limit((string) $value, 200), $tags),
            fn (string $value) => $value !== '',
        ));
        if ($tags !== []) {
            $event['tags'] = $tags;
        }

        $context = $this->safely(fn () => $this->context($logContext), []);
        if ($context !== []) {
            $event['context'] = $context;
        }

        $event['runtime'] = $this->runtime();

        $breadcrumbs = $this->breadcrumbs->all();
        if ($breadcrumbs !== []) {
            $event['breadcrumbs'] = $breadcrumbs;
        }

        return $this->limitSize($event);
    }

    /** @return array<string, mixed> */
    public function runtime(): array
    {
        return [
            'php' => PHP_VERSION,
            'laravel' => $this->app->version(),
            'hostname' => Text::limit((string) (gethostname() ?: ''), 128) ?: null,
            'sapi' => PHP_SAPI,
        ];
    }

    /**
     * Kontejner právě obsluhovaného požadavku. Octane (a podobné dlouho běžící servery) obsluhuje každý požadavek
     * v klonu aplikace a přepne na něj Container::getInstance(); kontejner z doby startu by měl starý požadavek
     * a uživatele. Bez Octane je to tatáž aplikace.
     */
    private function current(): Container
    {
        return Container::getInstance();
    }

    /**
     * Právě obsluhovaný HTTP požadavek. V konzoli (příkaz, worker) Laravel váže náhradní požadavek bez route –
     * ten se nepočítá; požadavek s route ano (i v testech, kde aplikace běží „v konzoli“).
     */
    private function httpRequest(): ?Request
    {
        $container = $this->current();
        if (! $container->bound('request')) {
            return null;
        }

        $request = $container->make('request');
        if (! $request instanceof Request) {
            return null;
        }

        return ! $this->app->runningInConsole() || $request->route() !== null ? $request : null;
    }

    /**
     * @param  array<string, string>  $tags
     * @return array<string, mixed>
     */
    private function request(Request $request, array &$tags): array
    {
        $route = $request->route();
        $routeName = is_object($route) && method_exists($route, 'getName') ? ($route->getName() ?? $route->uri()) : null;
        if (is_string($routeName) && $routeName !== '') {
            $tags['route'] = $routeName;
        }

        $headers = [];
        foreach ((array) ($this->config['request_headers'] ?? []) as $name) {
            if (is_string($name) && $request->headers->has($name)) {
                $headers[$name] = Text::limit((string) $request->headers->get($name), 1024);
            }
        }

        // JSON tělo (Livewire, API) čte přímo – request bag ho obsahuje jen u požadavku z Request::capture().
        $body = $request->isJson() ? (array) $request->json()->all() : $request->request->all();
        $fields = array_merge(array_keys($body), array_keys($request->files->all()));

        $this->livewire($request, $tags);

        $referer = $request->headers->get('referer');

        return [
            'method' => $request->getMethod(),
            'url' => $this->scrubber->scrubUrl(Text::limit($request->fullUrl(), 2048)),
            'route' => $routeName,
            'referer' => is_string($referer) && $referer !== '' ? $this->scrubber->scrubUrl(Text::limit($referer, 2048)) : null,
            'headers' => $this->scrubber->scrub($headers),
            'body_fields' => array_values(array_map(fn ($key) => Text::limit((string) $key, 128), array_slice(array_unique($fields), 0, 50))),
        ];
    }

    /**
     * Livewire/Filament: všechny akce jdou přes POST /livewire/update – skutečnou komponentu a volanou metodu
     * je potřeba vyčíst z payloadu, jinak by všechny chyby vypadaly stejně (zadání 7.2).
     *
     * @param  array<string, string>  $tags
     */
    private function livewire(Request $request, array &$tags): void
    {
        $components = $request->input('components');
        if (! is_array($components) || $components === []) {
            return;
        }

        $chosen = null;
        foreach ($components as $component) {
            if (! is_array($component) || ! is_string($component['snapshot'] ?? null)) {
                continue;
            }

            $snapshot = json_decode($component['snapshot'], true);
            $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? null) : null;
            if (! is_string($name)) {
                continue;
            }

            $calls = is_array($component['calls'] ?? null) ? $component['calls'] : [];
            $method = isset($calls[0]['method']) && is_string($calls[0]['method']) ? $calls[0]['method'] : null;
            $updates = is_array($component['updates'] ?? null) && $component['updates'] !== [];

            $candidate = ['name' => $name, 'method' => $method ?? ($updates ? '$set' : null)];
            if ($chosen === null || ($chosen['method'] === null && $candidate['method'] !== null) || ($method !== null && $chosen['method'] === '$set')) {
                $chosen = $candidate;
            }
        }

        if ($chosen === null) {
            return;
        }

        $tags['livewire.component'] = $chosen['name'];
        if ($chosen['method'] !== null) {
            $tags['livewire.method'] = $chosen['method'];
        }
    }

    /**
     * @param  array<mixed>  $logContext
     * @return array<string, string>|null
     */
    private function user(array $logContext): ?array
    {
        $user = null;

        $container = $this->current();
        if ($container->bound('auth')) {
            $guard = $container->make('auth')->guard();
            // Jen už načtený uživatel – zachycení nesmí kvůli uživateli spouštět dotazy do DB.
            if (method_exists($guard, 'hasUser') && $guard->hasUser()) {
                $user = $guard->user();
            }
        }

        $id = $user !== null && method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($logContext['userId'] ?? null);
        if ($id === null || $id === '' || ! is_scalar($id)) {
            return null;
        }

        $data = ['id' => (string) $id];

        if (($this->config['send_user_pii'] ?? false) && is_object($user)) {
            foreach (['name', 'email'] as $attribute) {
                $value = $user->{$attribute} ?? null;
                if (is_string($value) && $value !== '') {
                    $data[$attribute] = Text::limit($value, 255);
                }
            }
        }

        return $data;
    }

    /** @return array<string, string|null>|null */
    private function console(): ?array
    {
        if (! $this->app->runningInConsole()) {
            return null;
        }

        $argv = $_SERVER['argv'] ?? null;
        if (is_array($argv) && isset($argv[0]) && is_string($argv[0]) && ! str_contains(basename($argv[0]), 'artisan')) {
            // Mimo artisan (phpunit, vlastní skript) – argumenty nepatří aplikaci, posílá se jen název skriptu.
            return ['command' => Text::limit(basename($argv[0]), 255), 'arguments' => null];
        }
        if (! is_array($argv) || ! isset($argv[1]) || ! is_string($argv[1])) {
            return null;
        }

        // U tinkeru je argumentem libovolný kód (--execute) – filtr podle názvů voleb by hesla v něm nepoznal.
        $arguments = in_array($argv[1], self::CODE_COMMANDS, true)
            ? []
            : $this->scrubber->scrubArguments(array_values(array_map('strval', array_slice($argv, 2))));

        return [
            'command' => Text::limit($argv[1], 255),
            'arguments' => $arguments === [] ? null : Text::limit(implode(' ', $arguments), 1024),
        ];
    }

    /**
     * @param  array<mixed>  $logContext
     * @return array<mixed>
     */
    private function context(array $logContext): array
    {
        foreach (self::RESERVED_CONTEXT as $key) {
            unset($logContext[$key]);
        }

        if ($logContext === []) {
            return [];
        }

        $normalizer = new Normalizer((int) ($this->config['limits']['context_string'] ?? 1024));

        return $this->scrubber->scrub((array) $normalizer->normalize($logContext));
    }

    /**
     * Událost nad limitem (výchozí 200 KB) se postupně ořezává: okolní řádky kódu, rámce, stopa, kontext, zprávy.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function limitSize(array $event): array
    {
        $limit = (int) ($this->config['limits']['event'] ?? 200 * 1024);

        $steps = [
            function (array $event): array {
                foreach ($event['exception'] ?? [] as $i => $exception) {
                    foreach (array_keys($exception['frames']) as $j) {
                        $event['exception'][$i]['frames'][$j]['context'] = null;
                    }
                }

                return $event;
            },
            function (array $event): array {
                foreach ($event['exception'] ?? [] as $i => $exception) {
                    $event['exception'][$i]['frames'] = array_slice($exception['frames'], 0, 10);
                }

                return $event;
            },
            function (array $event): array {
                unset($event['breadcrumbs']);

                return $event;
            },
            function (array $event): array {
                if (isset($event['context'])) {
                    $event['context'] = ['_truncated' => 'kontext byl příliš velký'];
                }

                return $event;
            },
            function (array $event): array {
                unset($event['request']['headers']);
                $event['message'] = Text::limit((string) $event['message'], 512);
                foreach ($event['exception'] ?? [] as $i => $exception) {
                    $event['exception'][$i]['message'] = Text::limit((string) $exception['message'], 512);
                }

                return $event;
            },
        ];

        foreach ($steps as $step) {
            if (strlen($this->encode($event)) <= $limit) {
                break;
            }

            $event = $step($event);
        }

        return $event;
    }

    /** @param  array<string, mixed>  $event */
    private function encode(array $event): string
    {
        return (string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Část události, která selže, se vynechá – zbytek se pošle (zadání 7.1: nikdy nevyhodit výjimku).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  T  $fallback
     * @return T
     */
    private function safely(callable $callback, mixed $fallback = null): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
