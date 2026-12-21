<?php

namespace Klaxon\Laravel\Http;

use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\Intervals;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Transport\Flusher;
use Klaxon\Laravel\Transport\Heartbeat;
use Klaxon\Laravel\Transport\HeartbeatSender;
use Throwable;

/**
 * Poke from the server (spec 5.9, 7.4; protocol ch. 6): verifies the HMAC signature and time and returns the client
 * state - this way the server checks that the application is alive. Processes the Klaxon queue and the fallback (with
 * a 5 s limit) only when cron does not: if `klaxon:flush` runs from the scheduler, it would be pointless. The route is
 * outside the "web" group - no session or CSRF.
 */
final class PokeController
{
    private const MAX_SKEW = 300;

    private const TIME_LIMIT = 5.0;

    /**
     * Cron counts as alive when klaxon:flush ran from the scheduler within its interval (KLAXON_FLUSH_INTERVAL) plus
     * this margin - with the default every minute that is 3 minutes. It then handles the queue itself.
     */
    private const SCHEDULE_ALIVE_MARGIN = 120;

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $secret = config('klaxon.poke_secret');
            if (! is_string($secret) || $secret === '') {
                return $this->json(['error' => 'Poking is not enabled.'], 404);
            }

            if (! $this->verified($request, $secret)) {
                return $this->json(['error' => 'Invalid signature.'], 401);
            }

            // The poke response is a heartbeat itself - jobs during it do not need to send one.
            app(HeartbeatSender::class)->markSent();
            $result = $this->scheduleAlive()
                ? ['processed' => 0, 'sent' => 0, 'failed' => 0, 'status' => 'skipped']
                : app(Flusher::class)->flush(self::TIME_LIMIT, 'poke', heartbeat: false);

            return $this->json(app(Heartbeat::class)->payload() + [
                'flushed' => [
                    'processed' => $result['processed'],
                    'sent' => $result['sent'],
                    'failed' => $result['failed'],
                    'status' => $result['status'],
                ],
            ]);
        } catch (Throwable $error) {
            InternalError::report($error);

            return $this->json(['error' => 'Internal error of the Klaxon library.'], 500);
        }
    }

    private function scheduleAlive(): bool
    {
        $last = app(StateStore::class)->read()['last_flush']['schedule'] ?? null;
        if (! is_string($last) || $last === '') {
            return false;
        }

        try {
            return (new DateTimeImmutable($last))->getTimestamp() >= time() - Intervals::flushMinutes() * 60 - self::SCHEDULE_ALIVE_MARGIN;
        } catch (Throwable) {
            return false;
        }
    }

    private function verified(Request $request, string $secret): bool
    {
        $timestamp = (string) $request->header('X-Klaxon-Timestamp', '');
        $signature = (string) $request->header('X-Klaxon-Signature', '');

        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_SKEW) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
