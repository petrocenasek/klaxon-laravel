<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use Klaxon\Laravel\Tests\Fixtures\Jobs\SyncOrdersJob;

/**
 * Context outside HTTP (spec 7.2): for a console command its name and arguments (sensitive options filtered),
 * for a job its class, queue, connection and attempt; the breadcrumbs belong only to that job.
 */
class ConsoleAndJobContextTest extends TestCase
{
    use InspectsOutbox;

    /** @var array<int, string>|null */
    private ?array $argv = null;

    protected function tearDown(): void
    {
        if ($this->argv !== null) {
            $_SERVER['argv'] = $this->argv;
        }

        parent::tearDown();
    }

    public function test_an_error_in_an_artisan_command_carries_the_command_and_filtered_arguments(): void
    {
        $this->argv = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', 'orders:sync', '--password=tajne', '--token', 'abc', '--force', '12'];

        Log::error('Synchronizace zakázek selhala');

        $event = $this->onlyEvent();
        $this->assertSame(['command' => 'orders:sync', 'arguments' => '--password=[Filtered] --token [Filtered] --force 12'], $event['console']);
        $this->assertArrayNotHasKey('request', $event);
    }

    public function test_tinker_code_is_never_sent_because_it_may_hold_anything(): void
    {
        $this->argv = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', 'tinker', '--execute', "Log::error('x', ['password' => 'tajne'])"];

        Log::error('Chyba z tinkeru');

        $this->assertSame(['command' => 'tinker', 'arguments' => null], $this->onlyEvent()['console']);
    }

    public function test_an_error_in_a_queued_job_carries_the_job(): void
    {
        config()->set('queue.default', 'sync');
        Log::info('Před jobem – do stopy jobu nepatří');

        dispatch(new SyncOrdersJob);

        $event = $this->onlyEvent();
        $this->assertSame(SyncOrdersJob::class, $event['job']['class']);
        $this->assertSame('sync', $event['job']['connection']);
        $this->assertSame(1, $event['job']['attempt']);
        $this->assertSame(SyncOrdersJob::class, $event['tags']['queue.job']);
        $this->assertSame(['Synchronizace začala'], array_column($event['breadcrumbs'], 'message'));
    }

    public function test_after_a_successful_job_the_job_context_is_gone(): void
    {
        config()->set('queue.default', 'sync');
        dispatch(new SyncOrdersJob);
        $this->assertNotEmpty($this->queuedEvents());
        Queue::fake([SendEvents::class]); // start with an empty queue

        Log::error('Chyba mimo job');

        $this->assertArrayNotHasKey('job', $this->onlyEvent());
    }
}
