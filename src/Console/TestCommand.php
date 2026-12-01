<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Exceptions\KlaxonTestException;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Transport\Transport;

/**
 * klaxon:test (zadání 7.7): vytvoří testovací výjimku a synchronně ji odešle mimo frontu; vypíše odpověď serveru.
 */
final class TestCommand extends Command
{
    protected $signature = 'klaxon:test';

    protected $description = 'Pošle na Klaxon testovací chybu (hned, mimo frontu) a vypíše odpověď serveru';

    public function handle(Klaxon $klaxon): int
    {
        if (! $klaxon->configured()) {
            $this->error('Klaxon není nastavený: chybí KLAXON_URL nebo KLAXON_KEY, případně je KLAXON_ENABLED=false.');

            return self::FAILURE;
        }

        try {
            throw new KlaxonTestException('Testovací chyba z příkazu klaxon:test – když ji vidíte v Klaxonu, knihovna funguje.');
        } catch (KlaxonTestException $exception) {
            // zachyceno záměrně, jen kvůli skutečnému stack trace
        }

        $builder = $this->laravel->make(EventBuilder::class);
        $event = $builder->complete(
            $builder->core('error', $exception->getMessage(), $exception, 'klaxon-test'),
            ['source' => 'klaxon:test'],
        );

        $url = rtrim((string) config('klaxon.url'), '/');
        $this->line('Odesílám testovací chybu na '.$url.' …');

        $result = $this->laravel->make(Transport::class)->send('/api/v1/events', [
            'sdk' => ['name' => Klaxon::SDK_NAME, 'version' => Klaxon::VERSION],
            'events' => [$event],
        ]);

        if ($result->status === 0) {
            $this->error('Server nedostupný – '.$result->describe());

            return self::FAILURE;
        }

        $this->line('Odpověď: HTTP '.$result->status);
        if ($result->body !== '') {
            $this->line($result->body);
        }

        if ($result->successful()) {
            $this->info('Hotovo – událost '.$event['event_id'].' by měla být vidět v přehledu projektu.');

            return self::SUCCESS;
        }

        $this->error('Server událost nepřijal: '.$result->describe());

        return self::FAILURE;
    }
}
