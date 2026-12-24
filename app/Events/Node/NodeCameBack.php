<?php

namespace App\Events\Node;

use App\Models\Node;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A node that was unreachable answered a status poll again. What the panel
 * couldn't send it meanwhile can go out now.
 */
class NodeCameBack
{
    use Dispatchable;

    public function __construct(public readonly Node $node) {}
}
