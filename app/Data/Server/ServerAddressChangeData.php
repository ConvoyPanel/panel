<?php

namespace App\Data\Server;

use App\Data\Server\Migration\AddressChangeData;
use App\Data\Server\Migration\PortChangeData;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/** The addresses and forwarded ports a move replaced, and when. */
class ServerAddressChangeData extends Data
{
    public function __construct(
        public readonly CarbonImmutable $changedAt,
        /** @var list<AddressChangeData> */
        #[DataCollectionOf(AddressChangeData::class)]
        public readonly array $addresses,
        /** @var list<PortChangeData> */
        #[DataCollectionOf(PortChangeData::class)]
        public readonly array $ports,
    ) {}
}
