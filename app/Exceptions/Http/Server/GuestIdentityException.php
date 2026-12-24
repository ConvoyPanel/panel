<?php

namespace App\Exceptions\Http\Server;

use App\Enums\Server\VmidOwner;
use App\Exceptions\HasErrorCode;
use App\Services\Servers\GuestIdentityService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The VM with a server's VMID isn't the server's, or can't be told to be. Nothing was sent to it.
 * See {@see GuestIdentityService}.
 */
class GuestIdentityException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(public readonly VmidOwner $owner, public readonly int $vmid)
    {
        parent::__construct(match ($owner) {
            VmidOwner::NO_GUEST => __("There's no VM with VMID :vmid on the server's node.", ['vmid' => $vmid]),
            VmidOwner::ANOTHER_GUEST => __("The VM with VMID :vmid on the server's node isn't this server's, so Convoy left it alone. An administrator has to look at it.", ['vmid' => $vmid]),
            default => __("Convoy can't tell whether the VM with VMID :vmid is this server's, so it left it alone. An administrator has to confirm it.", ['vmid' => $vmid]),
        });
    }

    public function errorCode(): string
    {
        return 'guest_not_recognized';
    }
}
