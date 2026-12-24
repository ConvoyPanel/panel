<?php

namespace App\Data\Server\Import;

use App\Data\Transformers\JsonObjectTransformer;
use App\Enums\Server\ImportBlockReason;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

/** A guest on a registered node that Convoy doesn't own, as `/cluster/resources` reports it. */
class ImportableGuestData extends Data
{
    public function __construct(
        public readonly int $nodeId,
        public readonly string $nodeName,
        public readonly int $vmid,
        public readonly ?string $name,
        public readonly string $status,
        public readonly int $cpuCount,
        /** Bytes. */
        public readonly int $memory,
        /** Bytes. */
        public readonly int $diskSize,
        public readonly int $uptimeInSeconds,
        /** Set when the list alone shows it can't be imported (a lock). The preview finds the rest. */
        public readonly ?ImportBlockReason $blockReason,
        /** @var array<string, mixed>|null */
        #[WithTransformer(JsonObjectTransformer::class)]
        public readonly ?array $blockProperties,
    ) {}
}
