<?php

namespace App\Data\Server\Migration;

use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\MigrationTransport;
use Spatie\LaravelData\Data;

/**
 * One way to send this server to one node, with the verdict on it. A member of
 * the server's cluster can have two, one per transport.
 */
class MigrationCandidateData extends Data
{
    public function __construct(
        public readonly int $nodeId,
        public readonly string $nodeName,
        /** @var list<string> */
        public readonly array $nodeTags,
        public readonly MigrationDisposition $disposition,
        /**
         * How the guest would get there. Shown because the two cost very
         * different things: one can move a running guest, the other cannot.
         */
        public readonly MigrationTransport $transport,
        /**
         * Roughly how many bytes cross the wire, for the transports where
         * something does. The server's provisioned disk, which is the number
         * the panel actually knows; the archive is compressed, so this is an
         * upper bound rather than a guess. Null when there is nothing useful
         * to say.
         */
        public readonly ?int $estimatedTransferBytes,
        /** Why it is blocked, or what the operator has to do about it. Null unless blocked. */
        public readonly ?string $blockedReason,
        /** The bridge the server would land on. Null for a server without one, or when no bridge there can take it. */
        public readonly ?string $bridgeName,
        /** Free space on the storage it would go to, or null when that isn't known or has to be picked first. */
        public readonly ?int $storageFreeBytes,
        /**
         * Whether PVE can move the guest without stopping it. False for a
         * stopped guest (nothing to keep running) and for every reallocation,
         * because a new address only reaches the guest through a reboot.
         */
        public readonly bool $canMigrateOnline,
        /** How many of the server's backups the node can't read. They stay where they are and can't be restored there. */
        public int $backupsLeftBehind = 0,
    ) {}
}
