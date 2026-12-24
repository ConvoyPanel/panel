<?php

namespace App\Enums\Server;

/**
 * A setting that was changed on a running server and only counts after a restart.
 *
 * Two kinds. Proxmox itself keeps the hardware ones back until the VM starts again. The guest
 * reads the others from its cloud-init drive, which it does at every boot, so a restart from
 * inside it is enough.
 */
enum PendingChange: string
{
    case PASSWORD = 'password';
    case SSH_KEYS = 'ssh_keys';
    case HOSTNAME = 'hostname';
    case NAMESERVERS = 'nameservers';
    case ADDRESSES = 'addresses';

    case MEMORY = 'memory';
    case CPU = 'cpu';
    case BOOT_ORDER = 'boot_order';
    /** The CPU type or whether the VM has a guest agent. */
    case HARDWARE = 'hardware';

    public function isAppliedByGuest(): bool
    {
        return match ($this) {
            self::PASSWORD, self::SSH_KEYS, self::HOSTNAME, self::NAMESERVERS, self::ADDRESSES => true,
            default => false,
        };
    }

    /** What a key in Proxmox's list of pending config changes stands for, if it is one of these. */
    public static function fromConfigKey(string $key): ?self
    {
        return match ($key) {
            'memory', 'balloon' => self::MEMORY,
            'cores', 'sockets', 'vcpus' => self::CPU,
            'boot' => self::BOOT_ORDER,
            'cpu', 'agent' => self::HARDWARE,
            default => null,
        };
    }
}
