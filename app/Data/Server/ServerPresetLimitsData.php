<?php

namespace App\Data\Server;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Optional;

/** The limits a preset saves, as `limits` of a new server. Null leaves one to whoever applies the preset. */
#[MapInputName(SnakeCaseMapper::class)]
class ServerPresetLimitsData extends Data
{
    public function __construct(
        public ?int $cpu = null,
        /** Bytes. */
        public ?int $memory = null,
        /** Bytes. */
        public ?int $disk = null,
        /**
         * Extra data disks. The attribute is needed: from the docblock alone these would be a
         * plain array, and a saved preset would come back without them.
         *
         * @var ServerPresetDiskData[]|null
         */
        #[DataCollectionOf(ServerPresetDiskData::class)]
        public ?array $disks = null,
        /** Bytes a month; -1 for unlimited. */
        public ?int $bandwidth = null,
        /** Bytes a second. Null is unlimited, so it's left out when the preset doesn't say. */
        public Optional|int|null $speedLimit = new Optional,
        public ?ServerPresetBackupLimitsData $backups = null,
        public ?int $networkInterfaceId = null,
        public ?int $vlanTag = null,
        public ?int $addressesIpv4Count = null,
        public ?int $addressesIpv6Count = null,
    ) {}
}
