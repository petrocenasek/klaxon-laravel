<?php

namespace Klaxon\Laravel\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

/** A job that logs an error - for the queue context test. */
class SyncOrdersJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Log::info('Synchronizace začala');
        Log::error('Synchronizace zakázek selhala');
    }
}
