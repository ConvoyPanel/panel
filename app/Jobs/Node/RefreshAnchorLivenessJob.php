<?php

namespace App\Jobs\Node;

use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\AnchorLivenessService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Asks one Anchor that stopped reporting whether it's there, so a dead one holds up no other. */
class RefreshAnchorLivenessJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    public function __construct(protected Node|Relay $installation) {}

    public function handle(AnchorLivenessService $liveness): void
    {
        $liveness->refresh($this->installation);
    }
}
