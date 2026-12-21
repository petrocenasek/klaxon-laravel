<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Klaxon\Laravel\Support\Intervals;

/**
 * Package registration (spec 7.4, 7.6): default configuration (level warning, the default application queue)
 * and klaxon:flush in the scheduler every minute, or every KLAXON_FLUSH_INTERVAL minutes.
 */
class ServiceProviderTest extends TestCase
{
    public function test_config_is_merged_with_defaults(): void
    {
        $this->assertSame('warning', config('klaxon.level'));
        $this->assertNull(config('klaxon.queue.name'), 'The default application queue - its worker processes it.');
        $this->assertSame(1000, config('klaxon.fallback.max_files'));
        $this->assertSame(7, config('klaxon.fallback.max_age_days'));
        $this->assertNull(config('klaxon.lottery'), 'The after-response lottery is gone - the queue sends.');
        $this->assertFalse(config('klaxon.send_user_pii'));
    }

    public function test_without_a_poke_secret_there_is_no_poke_route(): void
    {
        $this->assertNull(Route::getRoutes()->getByName('klaxon.flush'));
        $this->post('/_klaxon/flush')->assertNotFound();
    }

    public function test_the_package_schedules_the_flush_every_minute(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'klaxon:flush'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }

    public function test_the_flush_interval_is_set_in_minutes_from_env(): void
    {
        foreach (['5' => '*/5 * * * *', '15' => '*/15 * * * *', '60' => '0 * * * *', ' 2 ' => '*/2 * * * *'] as $value => $expression) {
            config()->set('klaxon.flush_interval', (string) $value);
            $this->assertSame($expression, Intervals::flushCron(), "KLAXON_FLUSH_INTERVAL={$value}");
        }

        config()->set('klaxon.flush_interval', '10');
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'klaxon:flush'));
        $this->assertSame('*/10 * * * *', $event->expression);
    }

    public function test_a_wrong_or_out_of_range_interval_falls_back_or_is_clamped(): void
    {
        foreach (['' => 1, 'abc' => 1, '0' => 1, '-5' => 1, '90' => 60, '2.6' => 3] as $value => $minutes) {
            config()->set('klaxon.flush_interval', (string) $value);
            $this->assertSame($minutes, Intervals::flushMinutes(), "KLAXON_FLUSH_INTERVAL={$value}");
        }

        foreach ([null => 5, 'x' => 5, '30' => 30, '5000' => 1440] as $value => $minutes) {
            config()->set('klaxon.heartbeat_interval', $value === '' ? null : (string) $value);
            $this->assertSame($minutes, Intervals::heartbeatMinutes(), "KLAXON_HEARTBEAT_INTERVAL={$value}");
        }
    }
}
