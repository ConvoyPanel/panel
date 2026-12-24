<?php

namespace App\Data\Server;

use App\Enums\Network\PortForwardProtocol;
use App\Enums\Server\ConnectAddressKind;
use Spatie\LaravelData\Data;

/** One of the addresses a server is reached at. */
class ConnectAddressData extends Data
{
    public function __construct(
        public ConnectAddressKind $kind,
        /** An IP address, or for a forward the address and port people connect to. */
        public string $value,
        /** For a forward, the server's port it leads to. */
        public ?int $port = null,
        public ?PortForwardProtocol $protocol = null,
    ) {}
}
