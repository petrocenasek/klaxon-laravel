<?php

namespace Klaxon\Laravel\Transport;

use Closure;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Support\InternalError;
use Throwable;

/**
 * Režim „lottery“ (zadání 7.4): po odeslání odpovědi uživateli s pravděpodobností 1:N odešle frontu.
 * Jen když fronta není prázdná a server umí ukončit odpověď dřív (FPM, LiteSpeed, FrankenPHP) –
 * na mod_php by uživatel čekal, tam je vypnutá.
 */
final class Lottery
{
    private const TIME_LIMIT = 2.0;

    /** Pro testy: náhrada losování a zjištění, jestli SAPI umí ukončit odpověď dřív. */
    public static ?Closure $draw = null;

    public static ?Closure $finishesEarly = null;

    public function __construct(
        private readonly Klaxon $klaxon,
        private readonly Spool $spool,
        private readonly Flusher $flusher,
    ) {}

    public function shouldRun(): bool
    {
        $odds = (int) ($this->klaxon->config()['lottery'] ?? 0);

        if ($odds <= 0 || ! $this->klaxon->active() || ! $this->finishesEarly()) {
            return false;
        }

        $won = self::$draw !== null ? (bool) (self::$draw)($odds) : random_int(1, $odds) === 1;

        return $won && $this->spool->hasPending();
    }

    public function run(): void
    {
        try {
            if ($this->shouldRun()) {
                $this->flusher->flush(self::TIME_LIMIT, 'lottery');
            }
        } catch (Throwable $error) {
            InternalError::report($error);
        }
    }

    private function finishesEarly(): bool
    {
        if (self::$finishesEarly !== null) {
            return (bool) (self::$finishesEarly)();
        }

        if (in_array(PHP_SAPI, ['cli', 'phpdbg', 'embed'], true)) {
            return false;
        }

        return function_exists('fastcgi_finish_request')
            || function_exists('litespeed_finish_request')
            || function_exists('frankenphp_finish_request');
    }
}
