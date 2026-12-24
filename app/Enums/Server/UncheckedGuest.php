<?php

namespace App\Enums\Server;

use App\Services\Servers\GuestIdentityGuard;

/**
 * Why a request may go to a VM that isn't the server's, or can't be told to be. Without one of
 * these, {@see GuestIdentityGuard} compares the VM with the server before the request is sent.
 *
 * GuestIdentityGuardTest lists every place that uses one, so that a new one is a decision.
 */
enum UncheckedGuest
{
    /** The request makes the VM. Proxmox refuses it when anything has the VMID. */
    case NEW;

    /** Reads the config that the VM is recognized by. */
    case COMPARED_BY_CALLER;

    /**
     * Read every few minutes for every server, where a second request each would add up. The sync
     * of speed limits reads each config about as often and flags a server whose VM was replaced,
     * and whoever uses this leaves such a server out.
     */
    case COMPARED_REGULARLY;

    /** Writes the UUID that the VM is recognized by from then on. */
    case GETS_ITS_UUID;

    /** A migration's copy, on a node and at a VMID that the server doesn't have yet or any more. */
    case MIGRATION_COPY;
}
