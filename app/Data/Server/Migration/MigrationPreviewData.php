<?php

namespace App\Data\Server\Migration;

use Spatie\LaravelData\Data;

/**
 * What one specific destination does to this server's addresses, resolved down
 * to the actual IPs, so the operator reads them before committing rather than
 * discovering them afterwards. Linode's precedent: the destination addresses
 * are shown while the move is still a choice.
 *
 * The reallocated set is computed by running the real allocator inside a
 * transaction that is then rolled back, so it is what the allocator would hand
 * out and not a second implementation of the same rules. A concurrent
 * allocation can still take one of them between the preview and the commit, so
 * these are a faithful preview and not a reservation.
 */
class MigrationPreviewData extends Data
{
    public function __construct(
        public readonly MigrationCandidateData $candidate,
        /** @var array<int, MigrationAddressData> addresses that stay with the server */
        public readonly array $preserved,
        /** @var array<int, MigrationAddressData> addresses that go back to their pool */
        public readonly array $released,
        /** @var array<int, MigrationAddressData> addresses the server would get instead */
        public readonly array $allocated,
        /**
         * True when the destination cannot cover what the server holds: the
         * counts are short, or the destination has no pool of that version at
         * all. Migration is refused rather than moving a server to an address
         * count it did not ask for.
         */
        public readonly bool $isShortOnAddresses,
        /** Room for the copy on both nodes. Null for `qm migrate`, which needs none. */
        public readonly ?MigrationSpaceData $space,
        /**
         * The storages the disks can go to. Empty when there is nothing to
         * pick, because they stay on storages that both nodes share.
         *
         * @var list<MigrationStorageData>
         */
        public readonly array $storages,
        /** The one the server goes to: the one asked for, or else one of the same name or the only one. Null when it has to be picked. */
        public readonly ?int $storageId,
        /** @var list<MigrationNetworkData> */
        public readonly array $networks,
        public readonly ?int $networkInterfaceId,
        /** Null when the server can't move there. */
        public readonly ?MigrationChangesData $changes,
    ) {}
}
