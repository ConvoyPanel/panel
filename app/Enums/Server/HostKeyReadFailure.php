<?php

namespace App\Enums\Server;

/**
 * Why the panel couldn't read a guest's SSH host keys just now.
 */
enum HostKeyReadFailure: string
{
    /** The VM isn't running. */
    case SERVER_STOPPED = 'server_stopped';

    /** The VM runs, but its guest agent doesn't answer or isn't enabled in Proxmox. */
    case AGENT_UNAVAILABLE = 'agent_unavailable';

    /**
     * The agent answers but refuses `guest-file-open`. RHEL, AlmaLinux and Rocky Linux ship
     * qemu-guest-agent with the file commands disabled in `/etc/sysconfig/qemu-ga`.
     */
    case FILE_READS_BLOCKED = 'file_reads_blocked';
}
