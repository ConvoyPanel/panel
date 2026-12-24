<?php

namespace App\Exceptions\Http\Server;

use App\Enums\Server\VmidOwner;
use App\Exceptions\HasErrorCode;
use App\Models\Server;
use App\Services\Servers\GuestIdentityService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The VM with a server's VMID isn't the server's, or can't be told to be. Nothing was sent to it.
 * See {@see GuestIdentityService}.
 */
class GuestIdentityException extends ConflictHttpException implements HasErrorCode
{
    /**
     * @param  bool  $isBeingCreated  Proxmox only writes whose VM it is once it has made the disks.
     * @param  ?Server  $holder  The server with the VM's UUID. Only where an administrator reads it.
     */
    public function __construct(
        public readonly VmidOwner $owner,
        public readonly int $vmid,
        public readonly bool $isBeingCreated = false,
        ?Server $holder = null,
    ) {
        parent::__construct(match (true) {
            $isBeingCreated => __("The server's virtual machine is still being created on its node. Try again when that has finished."),
            $holder !== null => __('The VM with VMID :vmid has the UUID of :name, which Convoy has on :node, VMID :holder_vmid.', [
                'vmid' => $vmid, 'name' => $holder->name, 'node' => $holder->node->display_name, 'holder_vmid' => $holder->vmid,
            ]),
            $owner === VmidOwner::NO_GUEST => __("There's no VM with VMID :vmid on the server's node.", ['vmid' => $vmid]),
            $owner === VmidOwner::ANOTHER_GUEST => __("The VM with VMID :vmid on the server's node isn't this server's, so Convoy left it alone. An administrator has to look at it.", ['vmid' => $vmid]),
            default => __("Convoy can't tell whether the VM with VMID :vmid is this server's, so it left it alone. An administrator has to confirm it.", ['vmid' => $vmid]),
        });
    }

    public function errorCode(): string
    {
        return $this->isBeingCreated ? 'server_locked' : 'guest_not_recognized';
    }
}
