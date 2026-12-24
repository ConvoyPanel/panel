<?php

namespace App\Data\Admin\Overview;

use App\Data\Server\Firewall\UnappliedNodeData;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** A firewall policy some nodes couldn't be given the latest change to. */
class UnappliedPolicyData extends Data
{
    /** @param  DataCollection<int, UnappliedNodeData>  $nodes */
    public function __construct(
        public string $uuid,
        public string $name,
        #[DataCollectionOf(UnappliedNodeData::class)]
        #[Unwrapped]
        public DataCollection $nodes,
    ) {}
}
