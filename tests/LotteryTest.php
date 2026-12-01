<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Http;
use Klaxon\Laravel\Tests\Concerns\InspectsSpool;
use Klaxon\Laravel\Transport\Lottery;

/**
 * Režim „lottery“ (zadání 7.4): po odpovědi s pravděpodobností 1:N, jen s neprázdnou frontou a jen když server
 * umí odpověď ukončit dřív – na mod_php ani v konzoli uživatel čekat nesmí.
 */
class LotteryTest extends TestCase
{
    use InspectsSpool;

    protected function setUp(): void
    {
        parent::setUp();

        Lottery::$finishesEarly = fn () => true;
        Lottery::$draw = fn () => true;
    }

    public function test_a_won_draw_flushes_a_non_empty_queue(): void
    {
        $this->spoolEvent('a');
        Http::fake(['*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202)]);

        $this->app->make(Lottery::class)->run();

        $this->assertSame([], $this->spoolFiles());
        $this->assertArrayHasKey('lottery', $this->state()['last_flush']);
    }

    public function test_it_does_not_run_where_the_user_would_wait(): void
    {
        $this->spoolEvent('a');
        Lottery::$finishesEarly = fn () => false;

        $this->assertFalse($this->app->make(Lottery::class)->shouldRun());
    }

    public function test_it_does_not_run_with_an_empty_queue_a_lost_draw_or_when_switched_off(): void
    {
        $lottery = $this->app->make(Lottery::class);
        $this->assertFalse($lottery->shouldRun(), 'Prázdná fronta.');

        $this->spoolEvent('a');
        $this->assertTrue($lottery->shouldRun());

        Lottery::$draw = fn () => false;
        $this->assertFalse($lottery->shouldRun(), 'Prohraný los.');

        Lottery::$draw = fn () => true;
        config()->set('klaxon.lottery', 0);
        $this->assertFalse($lottery->shouldRun(), 'KLAXON_LOTTERY=0.');
    }

    public function test_the_odds_are_one_in_n(): void
    {
        $odds = [];
        Lottery::$draw = function (int $n) use (&$odds): bool {
            $odds[] = $n;

            return false;
        };
        config()->set('klaxon.lottery', 250);
        $this->spoolEvent('a');

        $this->app->make(Lottery::class)->shouldRun();

        $this->assertSame([250], $odds);
    }

    public function test_the_cli_never_finishes_early_by_itself(): void
    {
        Lottery::$finishesEarly = null;
        $this->spoolEvent('a');

        $this->assertFalse($this->app->make(Lottery::class)->shouldRun());
    }
}
