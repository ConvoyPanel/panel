<?php

namespace App\Exceptions\Service\Server;

use App\Models\Node;
use RuntimeException;

/** A VM that a migration left on another node runs, so somebody may use it. */
class LeftoverInUseException extends RuntimeException
{
    public function __construct(Node $node, int $vmid)
    {
        parent::__construct(__("VMID :vmid on :node is running, so Convoy didn't delete it. A migration of this server left it there. Import it if it's in use, or stop it in Proxmox. Then delete the server again.", [
            'vmid' => $vmid,
            'node' => $node->name,
        ]));
    }
}
