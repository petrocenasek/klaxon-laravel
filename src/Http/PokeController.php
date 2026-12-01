<?php

namespace Klaxon\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Transport\Flusher;
use Klaxon\Laravel\Transport\Heartbeat;
use Throwable;

/**
 * Šťouchnutí ze serveru (zadání 5.9, 7.4; protokol kap. 6) pro aplikace bez cronu: ověří HMAC podpis a čas,
 * odešle frontu s limitem 5 s a vrátí stav fronty. Route je mimo skupinu „web“ – bez session a CSRF.
 */
final class PokeController
{
    private const MAX_SKEW = 300;

    private const TIME_LIMIT = 5.0;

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

            $flusher = app(Flusher::class);
            $result = $flusher->flush(self::TIME_LIMIT, 'poke', heartbeat: false);
            $flusher->markHeartbeat();

            return $this->json(app(Heartbeat::class)->payload() + [
                'flushed' => ['sent' => $result['sent'], 'failed' => $result['failed'], 'status' => $result['status']],
            ]);
        } catch (Throwable $error) {
            InternalError::report($error);

            return $this->json(['error' => 'Interní chyba knihovny Klaxon.'], 500);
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
