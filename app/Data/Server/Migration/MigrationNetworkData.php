<?php

namespace App\Data\Server\Migration;

use Spatie\LaravelData\Data;

/** A network on the destination, and what it does to the server's addresses. */
class MigrationNetworkData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        /** Whether the server's addresses work on it. It gets new ones from it otherwise. */
        public readonly bool $keepsAddresses,
        /**
         * The pools the server's addresses are from that this network isn't attached to.
         *
         * @var list<string>
         */
        public readonly array $missingPools,
        /** Free addresses in its pools, IPv4 where they have both. Null when nothing keeps count of them. */
        public readonly ?int $freeAddresses,
        /** Why the server can't go on it, or null when it can. */
        public readonly ?string $refusal,
    ) {}
}
