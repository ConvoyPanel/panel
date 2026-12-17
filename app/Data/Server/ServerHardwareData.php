<?php

namespace App\Data\Server;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The guest settings an operator changes after the build, read from its config in Proxmox.
 */
#[TypeScript]
class ServerHardwareData extends Data
{
    public function __construct(
        /** The CPU model QEMU shows the guest: `host`, `x86-64-v2-AES`, `kvm64` and so on. */
        public string $cpuType,
        /** Whether Proxmox starts the guest when the node boots. */
        public bool $startOnBoot,
        /** Whether the guest has the QEMU guest agent's channel. */
        public bool $qemuAgent,
        /** Changes Proxmox holds until the guest is next started from off. */
        public bool $hasPendingChanges,
    ) {}
}
