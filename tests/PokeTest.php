<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use RuntimeException;

/**
 * Poke from the server (spec 5.9, 7.4; protocol ch. 6): route POST /_klaxon/flush only with KLAXON_POKE_SECRET,
 * outside the "web" group; a valid HMAC signature with a time within +-5 min returns the client state (so the server
 * checks that the app is alive), otherwise 401. Processes the Klaxon queue only in an app where cron does not
 * (klaxon:flush from the scheduler).
 */
class PokeTest extends TestCase
{
    use InspectsOutbox;

    private const SECRET = 'poke-tajemstvi-pro-testy';

    protected bool $realQueue = true;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('klaxon.poke_secret', self::SECRET);
        $app['config']->set('klaxon.queue.name', 'klaxon');
    }

    /** An error captured in an application without a worker: the job waits in the klaxon queue. */
    private function queuedError(): void
    {
        report(new RuntimeException('Zakázka nejde uložit'));
        $this->app->make(Outbox::class)->flush();
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_signed_poke_processes_the_klaxon_queue_and_returns_its_state(): void
    {
        $this->queuedError();
        Http::fake(['*/api/v1/events' => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202)]);

        $response = $this->poke();

        $response->assertOk();
        $response->assertJsonPath('flushed.processed', 1);
        $response->assertJsonPath('flushed.status', 'ok');
        $response->assertJsonPath('sdk.name', 'klaxon-laravel');
        $response->assertJsonPath('release', '1.0.28');
        $response->assertJsonPath('queue.pending', 0);
        $response->assertJsonPath('modes', ['queue', 'schedule', 'poke']);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertArrayHasKey('poke', $this->state()['last_flush']);
        $this->assertNotNull($this->state()['last_heartbeat_at'], 'The poke response counts as a heartbeat.');
        Http::assertSentCount(1);
    }

    public function test_when_cron_handles_the_queue_a_poke_only_checks_that_the_app_lives(): void
    {
        $this->queuedError();
        $this->setState(['last_flush' => ['schedule' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 70)]]);
        Http::fake();

        $response = $this->poke();

        $response->assertOk();
        $response->assertJsonPath('flushed.status', 'skipped');
        $response->assertJsonPath('flushed.processed', 0);
        $response->assertJsonPath('queue.pending', 1);
        $this->assertSame(1, DB::table('jobs')->count(), 'It leaves the job to cron.');
        $this->assertArrayNotHasKey('poke', $this->state()['last_flush']);
        $this->assertNotNull($this->state()['last_heartbeat_at'], 'The check alone counts as a heartbeat too.');
        Http::assertNothingSent();
    }

    public function test_with_a_longer_flush_interval_cron_still_counts_as_alive_between_its_runs(): void
    {
        $this->queuedError();
        config()->set('klaxon.flush_interval', '10');
        $this->setState(['last_flush' => ['schedule' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 9 * 60)]]);
        Http::fake();

        $this->poke()->assertOk()->assertJsonPath('flushed.status', 'skipped');

        $this->setState(['last_flush' => ['schedule' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 13 * 60)]]);
        Http::fake(['*/api/v1/events' => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202)]);
        $this->poke()->assertOk()->assertJsonPath('flushed.status', 'ok');
    }

    public function test_when_cron_stopped_the_poke_takes_over_sending(): void
    {
        $this->queuedError();
        $this->setState(['last_flush' => ['schedule' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 600)]]);
        Http::fake(['*/api/v1/events' => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202)]);

        $this->poke()->assertOk()->assertJsonPath('flushed.status', 'ok')->assertJsonPath('flushed.processed', 1);

        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_wrong_signature_is_refused(): void
    {
        $this->queuedError();
        Http::fake();

        $this->poke(signature: 'sha256='.str_repeat('0', 64))->assertUnauthorized();
        $this->poke(secret: 'jine-tajemstvi')->assertUnauthorized();

        Http::assertNothingSent();
        $this->assertSame(1, DB::table('jobs')->count());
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
