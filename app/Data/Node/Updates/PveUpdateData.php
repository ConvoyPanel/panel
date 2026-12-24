<?php

namespace App\Data\Node\Updates;

use App\Models\Node;
use Spatie\LaravelData\Data;

/**
 * What a node's own package repositories offer that an admin should know about:
 * a newer Proxmox VE, kernel or QEMU. At least one of them is set.
 */
class PveUpdateData extends Data
{
    public function __construct(
        /** Proxmox VE itself, such as `9.2.4`. */
        public ?string $version,
        /** Such as `7.0.14-36`. */
        public ?string $kernelVersion,
        /** Such as `11.1.3-4`. */
        public ?string $qemuVersion,
        /** How many packages the node has updates for, these among them. */
        public int $packagesCount,
    ) {}

    /** Null when there is none of the three, however many other packages are waiting. */
    public static function fromNode(Node $node): ?self
    {
        $update = new self(
            version: $node->pve_update_version,
            kernelVersion: $node->pve_kernel_update_version,
            qemuVersion: $node->pve_qemu_update_version,
            packagesCount: (int) $node->pve_updates_count,
        );

        return $update->version ?? $update->kernelVersion ?? $update->qemuVersion ? $update : null;
    }
}
