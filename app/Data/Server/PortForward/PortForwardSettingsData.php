<?php

namespace App\Data\Server\PortForward;

use App\Enums\Network\PortForwardUnavailableReason;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class PortForwardSettingsData extends Data
{
    public function __construct(
        public ?PortForwardUnavailableReason $unavailableReason,
        public ?int $rangeStart,
        public ?int $rangeEnd,
        /** Forwards this server may have; null for no cap. */
        public ?int $limit,
        public ?string $publicAddress,
        public ?string $privateAddress,
        /** @var DataCollection<int, PortForwardData> */
        #[Unwrapped]
        public DataCollection $forwards,
    ) {}
}
