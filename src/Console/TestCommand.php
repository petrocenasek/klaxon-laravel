<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Exceptions\KlaxonTestException;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Transport\Transport;

/**
 * klaxon:test (spec 7.7): creates a test exception and sends it synchronously, bypassing the queue; prints the
 * server response.
 */
final class TestCommand extends Command
{
    protected $signature = 'klaxon:test';

    protected $description = 'Sends a test error to Klaxon (now, bypassing the queue) and prints the server response';

    public function handle(Klaxon $klaxon): int
    {
        if (! $klaxon->configured()) {
            $this->error('Klaxon is not configured: KLAXON_URL or KLAXON_KEY is missing, or KLAXON_ENABLED=false.');

            return self::FAILURE;
        }

        try {
            throw new KlaxonTestException('Test error from klaxon:test - if you see it in Klaxon, the library works.');
        } catch (KlaxonTestException $exception) {
            // caught on purpose, only to get a real stack trace
        }

        $builder = $this->laravel->make(EventBuilder::class);
        $event = $builder->complete(
            $builder->core('error', $exception->getMessage(), $exception, 'klaxon-test'),
            ['source' => 'klaxon:test'],
        );

        $url = rtrim((string) config('klaxon.url'), '/');
        $this->line('Sending a test error to '.$url.' ...');

        $result = $this->laravel->make(Transport::class)->send('/api/v1/events', [
            'sdk' => ['name' => Klaxon::SDK_NAME, 'version' => Klaxon::VERSION],
            'events' => [$event],
        ]);

        if ($result->status === 0) {
            $this->error('Server unreachable - '.$result->describe());

            return self::FAILURE;
        }

        $this->line('Response: HTTP '.$result->status);
        if ($result->body !== '') {
            $this->line($result->body);
        }

        if ($result->successful()) {
            $this->info('Done - event '.$event['event_id'].' should be visible in the project overview.');

            return self::SUCCESS;
        }

        $this->error('The server did not accept the event: '.$result->describe());

        return self::FAILURE;
    }
}
