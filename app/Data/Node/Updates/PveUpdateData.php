<?php

namespace App\Data\Node\Updates;

use App\Models\Node;
use Spatie\LaravelData\Data;

/**
 * What an admin should know about updating a node's Proxmox VE: a newer
 * Proxmox VE, kernel or QEMU in its repositories, a kernel that only needs a
 * restart, or that it has no repository to get any of them from.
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
        /** The kernel it runs. Null when it hasn't said. */
        public ?string $currentKernelVersion,
        /** The QEMU it has. Null when it hasn't said. */
        public ?string $currentQemuVersion,
        /** A newer kernel that is installed. The node uses it after a restart. */
        public ?string $restartKernelVersion,
        /** False on a node that can't get updates: no Proxmox repository, or one it has no subscription for. */
        public bool $hasRepository,
        /** When the panel read all this. */
        public ?string $checkedAt,
    ) {}

    /** Null when there is none of it, however many other packages are waiting. */
    public static function fromNode(Node $node): ?self
    {
        $update = new self(
            version: $node->pve_update_version,
            kernelVersion: $node->pve_kernel_update_version,
            qemuVersion: $node->pve_qemu_update_version,
            packagesCount: (int) $node->pve_updates_count,
            currentKernelVersion: $node->pve_kernel_version,
            currentQemuVersion: $node->pve_qemu_version,
            restartKernelVersion: $node->pve_kernel_pending_version,
            hasRepository: $node->pve_has_repository ?? true,
            checkedAt: $node->pve_checked_at?->toIso8601String(),
        );

        $isWorthMentioning = ($update->version ?? $update->kernelVersion ?? $update->qemuVersion ?? $update->restartKernelVersion) !== null
            || ! $update->hasRepository;

        return $isWorthMentioning ? $update : null;
    }
}
