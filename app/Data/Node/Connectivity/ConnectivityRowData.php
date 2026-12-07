<?php

namespace App\Data\Node\Connectivity;

use App\Enums\Node\ConnectivityPath;
use App\Enums\Node\ConnectivityState;
use Spatie\LaravelData\Data;

class ConnectivityRowData extends Data
{
    public function __construct(
        public ConnectivityPath $path,
        public ConnectivityState $state,
        /** The address this path uses right now. */
        public ?string $address,
        /** Whether that address is an override set for this node rather than the default. */
        public bool $overridden,
        /** One line on what is wrong or what to know. Null when there is nothing to say. */
        public ?string $detail,
        /** Whether the path is encrypted without the certificate being checked. */
        public bool $unverified = false,
    ) {}
}
