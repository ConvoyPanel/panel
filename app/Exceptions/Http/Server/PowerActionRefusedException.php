<?php

namespace App\Exceptions\Http\Server;

use App\Enums\Server\FailureCause;
use App\Exceptions\HasCustomerMessage;
use App\Support\FailureReason;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Proxmox accepted a power command and its task failed, right away as a rule. The command did
 * nothing to the guest, so the state the user is looking at won't change.
 */
class PowerActionRefusedException extends ConflictHttpException implements HasCustomerMessage
{
    public readonly FailureCause $cause;

    public function __construct(string $reason)
    {
        $this->cause = FailureCause::classify($reason);

        parent::__construct($this->cause === FailureCause::GuestLocked
            ? __('The server is busy with another task on its node, such as a backup. Try again when it finishes.')
            : __('Proxmox refused: :reason', ['reason' => FailureReason::clean($reason)]));
    }

    public function customerMessage(): string
    {
        return $this->cause === FailureCause::GuestLocked ? $this->getMessage() : $this->cause->summary();
    }

    public function errorCode(): string
    {
        return $this->cause === FailureCause::GuestLocked ? 'server_locked' : 'power_action_refused';
    }
}
