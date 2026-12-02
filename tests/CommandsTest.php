<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;

/**
 * Commands (spec 7.7): klaxon:install, klaxon:test (synchronously, bypassing the queue), klaxon:flush, klaxon:status.
 */
class CommandsTest extends TestCase
{
    use InspectsOutbox;

    public function test_klaxon_test_sends_a_test_exception_right_away_and_prints_the_response(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = json_decode((string) gzdecode($request->body()), true);

            return Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202);
        });

        $this->artisan('klaxon:test')
            ->expectsOutputToContain('Response: HTTP 202')
            ->assertSuccessful();

        $event = $sent[0]['events'][0];
        $this->assertSame('klaxon-test', $event['fingerprint']);
        $this->assertSame('Klaxon\\Laravel\\Exceptions\\KlaxonTestException', $event['exception'][0]['type']);
        $this->assertSame('klaxon:test', $event['context']['source']);
        $this->assertSame([], $this->queuedEvents(), 'Bypassing the queue.');
    }

    public function test_klaxon_test_reports_an_unreachable_server_and_a_refused_key(): void
    {
        $down = true;
        Http::fake(function () use (&$down) {
            return $down
                ? throw new ConnectionException('Connection refused')
                : Http::response(['error' => 'Unknown key.'], 401);
        });

        $this->artisan('klaxon:test')->expectsOutputToContain('Server unreachable')->assertFailed();

        $down = false;
        $this->artisan('klaxon:test')->expectsOutputToContain('HTTP 401: Unknown key.')->assertFailed();
    }

    public function test_klaxon_test_without_configuration_says_what_is_missing(): void
    {
        config()->set('klaxon.key', null);
        Http::fake();

        $this->artisan('klaxon:test')->expectsOutputToContain('KLAXON_URL or KLAXON_KEY is missing')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_klaxon_flush_sends_the_fallback_when_the_queue_is_not_usable(): void
    {
        config()->set('klaxon.queue.connection', 'sync');
        config()->set('queue.connections.sync', ['driver' => 'sync']);
        $this->storeFallback([$this->sampleEvent('a')]);
        Http::fake(['*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => [], 'status' => 'ok'], 202)]);

        $this->artisan('klaxon:flush')->expectsOutputToContain('sent from the fallback 1')->assertSuccessful();

        $this->assertSame([], $this->fallbackEvents());
    }

    public function test_klaxon_status_shows_the_configuration_without_the_key_and_the_queue(): void
    {
        $this->storeFallback([$this->sampleEvent('a')]);
        $this->setState(['dropped_total' => 3, 'last_error' => 'HTTP 502: Bad Gateway', 'last_error_at' => '2026-12-01T10:00:00.000Z']);

        $this->artisan('klaxon:status')
            ->expectsOutputToContain('https://klaxon.test')
            ->expectsOutputToContain('| set ')
            ->expectsOutputToContain('HTTP 502: Bad Gateway')
            ->expectsOutputToContain('Events in the fallback')
            ->doesntExpectOutputToContain(self::KEY)
            ->assertSuccessful();
    }

    public function test_klaxon_install_publishes_the_config_and_fills_env_example(): void
    {
        $env = $this->app->basePath('.env.example');
        $config = config_path('klaxon.php');
        $originalEnv = is_file($env) ? file_get_contents($env) : null;
        file_put_contents($env, "APP_NAME=Test\n");

        try {
            $this->artisan('klaxon:install')
                ->expectsOutputToContain('KLAXON_URL, KLAXON_KEY, KLAXON_QUEUE, KLAXON_POKE_SECRET')
                ->expectsOutputToContain('is writable')
                ->assertSuccessful();

            $this->assertFileExists($config);
            $this->assertStringContainsString("KLAXON_URL=\nKLAXON_KEY=\nKLAXON_QUEUE=\nKLAXON_POKE_SECRET=\n", (string) file_get_contents($env));

            // The second run adds nothing.
            $this->artisan('klaxon:install')->expectsOutputToContain('already contains the KLAXON_* variables')->assertSuccessful();
            $this->assertSame(1, substr_count((string) file_get_contents($env), 'KLAXON_URL='));
        } finally {
            $originalEnv === null ? @unlink($env) : file_put_contents($env, $originalEnv);
            @unlink($config);
        }
    }
}
