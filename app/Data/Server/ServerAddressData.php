<?php

namespace App\Data\Server;

use App\Enums\Network\AddressVersion;
use App\Models\Address;
use App\Models\Server;
use Spatie\LaravelData\Data;

/** An address a server holds, as its admin page lists it. */
class ServerAddressData extends Data
{
    public function __construct(
        public int $id,
        public AddressVersion $version,
        public string $ip,
        public int $prefixLength,
        public ?string $gateway,
        public ?string $macAddress,
        /**
         * Cloud-init configures the primary address of each version on the
         * guest. The others are only let through its firewall.
         */
        public bool $isPrimary,
    ) {}

    public static function fromAddress(Address $address, Server $server): self
    {
        return new self(
            id: $address->id,
            version: $address->version,
            ip: $address->ip,
            prefixLength: $address->prefix_length,
            gateway: $address->gateway,
            macAddress: $address->mac_address,
            isPrimary: in_array($address->id, [$server->primary_ipv4_address_id, $server->primary_ipv6_address_id], true),
        );
    }
}
