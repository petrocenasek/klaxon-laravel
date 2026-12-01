<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Klaxon\Laravel\Tests\Concerns\InspectsSpool;

/**
 * Šťouchnutí ze serveru (zadání 5.9, 7.4; protokol kap. 6): route POST /_klaxon/flush jen s KLAXON_POKE_SECRET,
 * mimo skupinu „web“; platný HMAC podpis s časem ±5 min odešle frontu a vrátí stav, jinak 401.
 */
class PokeTest extends TestCase
{
    use InspectsSpool;

    private const SECRET = 'poke-tajemstvi-pro-testy';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('klaxon.poke_secret', self::SECRET);
    }

    public function test_a_signed_poke_flushes_the_queue_and_returns_its_state(): void
    {
        $this->spoolEvent('a');
        Http::fake(['*/api/v1/events' => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202)]);

        $response = $this->poke();

        $response->assertOk();
        $response->assertJsonPath('flushed.sent', 1);
        $response->assertJsonPath('flushed.failed', 0);
        $response->assertJsonPath('sdk.name', 'klaxon-laravel');
        $response->assertJsonPath('release', '1.0.28');
        $response->assertJsonPath('queue.pending', 0);
        $response->assertJsonPath('modes', ['schedule', 'poke', 'lottery']);
        $this->assertSame([], $this->spoolFiles());
        $this->assertArrayHasKey('poke', $this->state()['last_flush']);
        $this->assertNotNull($this->state()['last_heartbeat_at'], 'Odpověď na šťouchnutí platí jako heartbeat.');
        Http::assertSentCount(1);
    }

    public function test_a_wrong_signature_is_refused(): void
    {
        $this->spoolEvent('a');
        Http::fake();

        $this->poke(signature: 'sha256='.str_repeat('0', 64))->assertUnauthorized();
        $this->poke(secret: 'jine-tajemstvi')->assertUnauthorized();

        Http::assertNothingSent();
        $this->assertCount(1, $this->spoolFiles());
    }

    public function test_a_signature_older_than_five_minutes_is_refused(): void
    {
        Http::fake();

        $this->poke(timestamp: time() - 301)->assertUnauthorized();
        $this->poke(timestamp: time() + 301)->assertUnauthorized();
        $this->poke(timestamp: time() - 290)->assertOk();
    }

    public function test_a_tampered_body_breaks_the_signature(): void
    {
        Http::fake();

        $this->poke(body: '{"project":"vnt"}', signedBody: '{"project":"jiny"}')->assertUnauthorized();
    }

    public function test_the_route_has_no_session_or_csrf_middleware(): void
    {
        $route = Route::getRoutes()->getByName('klaxon.flush');

        $this->assertNotNull($route);
        $this->assertSame('_klaxon/flush', $route->uri());
        $this->assertSame([], $route->gatherMiddleware());
    }

    private function poke(
        ?int $timestamp = null,
        ?string $signature = null,
        string $secret = self::SECRET,
        string $body = '{"project":"vnt"}',
        ?string $signedBody = null,
    ): TestResponse {
        $timestamp ??= time();
        $signature ??= 'sha256='.hash_hmac('sha256', $timestamp.'.'.($signedBody ?? $body), $secret);

        return $this->call('POST', '/_klaxon/flush', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KLAXON_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_KLAXON_SIGNATURE' => $signature,
        ], $body);
    }
}
