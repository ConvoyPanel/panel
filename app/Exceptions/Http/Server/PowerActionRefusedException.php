<?php

namespace App\Exceptions\Http\Server;

use App\Enums\Server\FailureCause;
use App\Exceptions\HasErrorCode;
use App\Support\FailureReason;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Proxmox accepted a power command and its task failed right away. The command never reached
 * the guest, so the state the user is looking at won't change.
 */
class PowerActionRefusedException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(string $reason)
    {
        parent::__construct(FailureCause::classify($reason) === FailureCause::GuestLocked
            ? __('The server is busy with another task on its node, such as a backup. Try again when it finishes.')
            : __('Proxmox refused: :reason', ['reason' => FailureReason::clean($reason)]));
    }

    public function errorCode(): string
    {
        return 'power_action_refused';
    }
}
