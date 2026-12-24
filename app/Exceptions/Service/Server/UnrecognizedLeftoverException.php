<?php

namespace App\Exceptions\Service\Server;

use App\Models\Node;
use RuntimeException;

/** A VM where a migration left one that nothing says the owner of, such as one that is half restored. */
class UnrecognizedLeftoverException extends RuntimeException
{
    public function __construct(Node $node, int $vmid)
    {
        parent::__construct(__("VMID :vmid on :node has a VM that Convoy can't tell apart from someone else's.", [
            'vmid' => $vmid,
            'node' => $node->name,
        ]));
    }
}
