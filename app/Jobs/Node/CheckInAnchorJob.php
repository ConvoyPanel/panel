<?php

namespace App\Jobs\Node;

use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\AnchorCheckInService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Tells an installation that stopped sending heartbeats where the panel is now. */
class CheckInAnchorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    public function __construct(protected Node|Relay $installation) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return $this->installation instanceof Node ? [new SkipIfNodeIsDown($this->installation)] : [];
    }

    public function handle(AnchorCheckInService $checkIns): void
    {
        try {
            $checkIns->checkIn($this->installation);
        } catch (AnchorRequestException $exception) {
            // It is asked again in a few minutes.
            Log::debug($exception->getMessage());
        }
    }
}
