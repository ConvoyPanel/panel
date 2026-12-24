<?php

namespace App\Data\Admin\Overview;

use App\Data\Transformers\JsonObjectTransformer;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

/**
 * Fleet-wide server counts.
 *
 * `$lifecycles` partitions the fleet -- every server is in exactly one lifecycle. `$ready`
 * leaves out suspended servers, which `$suspended` counts instead. `$suspended` counts every
 * suspended server, so one that is also installing, failed or deleting is counted in both.
 */
class ServerBreakdownData extends Data
{
    /**
     * @param  array<string, int>  $lifecycles  Raw per-lifecycle counts (lifecycle value => count),
     *                                          so the UI can render buckets we don't call out explicitly.
     */
    public function __construct(
        public int $total,
        public int $ready,
        /** Created without an OS, which the owner still has to choose. */
        public int $waiting,
        public int $installing,
        public int $restoring,
        public int $migrating,
        public int $deleting,
        public int $failed,
        public int $suspended,
        /**
         * Servers whose placement the reconciler flagged for a human (see
         * ServerPlacementService). Like `$suspended`, an independent axis --
         * not a lifecycle slice.
         */
        public int $flagged,
        /**
         * The one server behind `$failed` or `$flagged`. Null when it's none or several, or when the
         * viewer may not see servers.
         */
        public ?ServerReferenceData $onlyFailed,
        public ?ServerReferenceData $onlyFlagged,
        /** How many of the flagged ones have no VM on their node anymore. */
        public int $missingGuests,
        #[WithTransformer(JsonObjectTransformer::class)]
        public array $lifecycles,
    ) {}
}
