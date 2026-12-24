<?php

namespace App\Data\Server\Migration;

use App\Enums\Network\PortForwardProtocol;
use Spatie\LaravelData\Data;

/**
 * A port forward that answers somewhere else after a move. `from` and `to` are
 * an address with the port, or only the port when no public address is known.
 */
class PortChangeData extends Data
{
    public function __construct(
        public readonly PortForwardProtocol $protocol,
        /** The port in the server it leads to. */
        public readonly int $privatePort,
        public readonly string $from,
        /** Null when it stops working there. */
        public readonly ?string $to,
    ) {}
}
