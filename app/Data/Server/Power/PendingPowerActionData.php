<?php

namespace App\Data\Server\Power;

use App\Enums\Server\PowerCommand;
use Spatie\LaravelData\Data;

/**
 * The power command currently in flight for a server, exposed on the server
 * state response so the UI can render "restart in progress…" and reject
 * duplicate/conflicting requests while it is held.
 *
 * `waitedSeconds` is the panel's own count, so a browser with a wrong clock shows the right time.
 * While a `shutdown` or a `restart` waits for the guest, `kill` and `reset` are accepted.
 */
class PendingPowerActionData extends Data
{
    public function __construct(
        public PowerCommand $command,
        public string $requestedAt,
        public int $waitedSeconds = 0,
    ) {}
}
