<?php

namespace App\Data\Server\Proxmox;

use App\Data\Server\Power\PendingPowerActionData;
use App\Data\Server\Power\PowerActionResultData;
use App\Enums\Server\PowerState;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Data;

class ServerStateData extends Data
{
    public function __construct(
        public PowerState $powerState,
        public float $cpuUsed,
        public int $memoryTotal,
        public int $memoryUsed,
        public int $uptime,
        // Populated by the controller from ServerPowerLockService — not part of
        // the raw Proxmox status, so fromRaw() leaves them null.
        public ?PendingPowerActionData $pendingPowerAction = null,
        public ?PowerActionResultData $lastPowerAction = null,
        // Bytes since the guest started, so they drop to zero on a restart.
        // The live charts turn two readings into a rate.
        public ?int $diskRead = null,
        public ?int $diskWrite = null,
        public ?int $netIn = null,
        public ?int $netOut = null,
        /**
         * Its process exists but runs nothing, as while a backup of a stopped guest is made.
         * Proxmox calls that running.
         */
        #[Hidden]
        public bool $isHeldPaused = false,
        /** A backup or another task on the node has it. */
        #[Hidden]
        public bool $isLocked = false,
    ) {}

    public static function fromRaw(array $raw): self
    {
        $qemuStatus = $raw['qmpstatus'] ?? null;
        $isHeldPaused = $qemuStatus === 'prelaunch';

        return new self(...[
            'powerState' => match (true) {
                $isHeldPaused => PowerState::STOPPED,
                // Proxmox pauses a guest whose disk it can't write to, and one can put itself to sleep.
                in_array($qemuStatus, ['paused', 'io-error', 'suspended'], true) => PowerState::PAUSED,
                default => PowerState::from($raw['status']),
            },
            'isHeldPaused' => $isHeldPaused,
            'isLocked' => isset($raw['lock']),
            'uptime' => $raw['uptime'],
            'cpuUsed' => $raw['cpu'],
            'memoryTotal' => $raw['maxmem'],
            'memoryUsed' => $raw['mem'],
            'diskRead' => $raw['diskread'] ?? null,
            'diskWrite' => $raw['diskwrite'] ?? null,
            'netIn' => $raw['netin'] ?? null,
            'netOut' => $raw['netout'] ?? null,
        ]);
    }
}
