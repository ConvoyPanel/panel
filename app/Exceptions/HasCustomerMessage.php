<?php

namespace App\Exceptions;

/**
 * A refusal whose message names a node or a storage, or quotes Proxmox. That is for staff, the log
 * and a failed job. A customer gets this one instead.
 */
interface HasCustomerMessage extends HasErrorCode
{
    public function customerMessage(): string;
}
