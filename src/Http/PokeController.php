<?php

namespace Klaxon\Laravel\Http;

use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Transport\Flusher;
use Klaxon\Laravel\Transport\Heartbeat;
use Klaxon\Laravel\Transport\HeartbeatSender;
use Throwable;

/**
 * Šťouchnutí ze serveru (zadání 5.9, 7.4; protokol kap. 6): ověří HMAC podpis a čas a vrátí stav klienta – server
 * tak ověří, že aplikace žije. Frontu Klaxonu a zálohu zpracuje (s limitem 5 s) jen tehdy, když to nedělá cron:
 * běží-li `klaxon:flush` ze scheduleru, bylo by to zbytečné. Route je mimo skupinu „web“ – bez session a CSRF.
 */
final class PokeController
{
    private const MAX_SKEW = 300;

    private const TIME_LIMIT = 5.0;

    /** Scheduler pouští klaxon:flush každou minutu; běh za poslední 3 minuty = cron žije a frontu zpracovává sám. */
    private const SCHEDULE_ALIVE = 180;

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $secret = config('klaxon.poke_secret');
            if (! is_string($secret) || $secret === '') {
                return $this->json(['error' => 'Šťouchání není zapnuté.'], 404);
            }

            if (! $this->verified($request, $secret)) {
                return $this->json(['error' => 'Neplatný podpis.'], 401);
            }

            // Odpověď na šťouchnutí je heartbeatem sama – úlohy během ní ho posílat nemusí.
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

            return $this->json(['error' => 'Interní chyba knihovny Klaxon.'], 500);
        }
    }

    private function scheduleAlive(): bool
    {
        $last = app(StateStore::class)->read()['last_flush']['schedule'] ?? null;
        if (! is_string($last) || $last === '') {
            return false;
        }

        try {
            return (new DateTimeImmutable($last))->getTimestamp() >= time() - self::SCHEDULE_ALIVE;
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
