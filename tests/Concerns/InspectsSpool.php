<?php

namespace Klaxon\Laravel\Tests\Concerns;

use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Spool\StateStore;

/**
 * Čtení lokální fronty v testech: soubory ve spool/ a sending/, jejich události a state.json.
 */
trait InspectsSpool
{
    /**
     * Soubory ve frontě. Nejdřív se zapíšou opakování nasčítaná v paměti – jako na konci požadavku.
     *
     * @return list<string>
     */
    protected function spoolFiles(string $directory = 'spool'): array
    {
        $this->app?->make(Spool::class)->flushPending();

        $files = glob($this->spoolPath.DIRECTORY_SEPARATOR.$directory.DIRECTORY_SEPARATOR.'*.json') ?: [];
        sort($files);

        return $files;
    }

    /** @return list<array<string, mixed>> */
    protected function spoolEvents(string $directory = 'spool'): array
    {
        return array_map(
            fn (string $file): array => json_decode((string) file_get_contents($file), true),
            $this->spoolFiles($directory),
        );
    }

    /** @return array<string, mixed> */
    protected function onlyEvent(): array
    {
        $events = $this->spoolEvents();
        $this->assertCount(1, $events, 'Ve frontě má být právě jedna událost.');

        return $events[0];
    }

    /** @return array<string, mixed> */
    protected function state(): array
    {
        return (new StateStore($this->spoolPath.DIRECTORY_SEPARATOR.'state.json'))->read();
    }

    /** @param  array<string, mixed>  $change */
    protected function setState(array $change): void
    {
        (new StateStore($this->spoolPath.DIRECTORY_SEPARATOR.'state.json'))->update(fn (array $state) => array_merge($state, $change));
    }

    /**
     * Zapíše do fronty hotovou událost (jako by ji tam dala dřívější chyba).
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function spoolEvent(string $name, array $overrides = [], string $directory = 'spool'): string
    {
        $path = $this->spoolPath.DIRECTORY_SEPARATOR.$directory;
        if (! is_dir($path)) {
            mkdir($path, 0775, true);
        }

        $event = array_merge([
            'event_id' => '0193d6a2-5f0e-7c1a-9b1e-'.str_pad(substr(md5($name), 0, 12), 12, '0'),
            'occurred_at' => gmdate('Y-m-d\TH:i:s').'.000Z',
            'first_occurred_at' => gmdate('Y-m-d\TH:i:s').'.000Z',
            'count' => 1,
            'level' => 'error',
            'environment' => 'production',
            'release' => '1.0.28',
            'platform' => 'php',
            'fingerprint' => null,
            'message' => 'Chyba '.$name,
        ], $overrides);

        $file = $path.DIRECTORY_SEPARATOR.$name.'.json';
        file_put_contents($file, json_encode($event));

        return $file;
    }
}
