<?php

namespace App\Traits\Jobs;

use App\Jobs\Middleware\GiveUpOnFailure;
use Illuminate\Support\Carbon;

use function now;

/**
 * For a step that is one short piece of work on a node. The guest it configures already has its
 * disk, so a node or an agent that restarts right then is waited out rather than failing the
 * install after three tries. An answer that won't change still ends the step at once.
 */
trait WaitsOutNodeFailures
{
    public function retryUntil(): Carbon
    {
        return now()->addMinutes(15);
    }

    protected function waitsOutNodeFailures(): GiveUpOnFailure
    {
        return new GiveUpOnFailure(minutes: 10);
    }
}
