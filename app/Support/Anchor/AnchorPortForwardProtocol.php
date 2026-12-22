<?php

namespace App\Support\Anchor;

/**
 * The panel's half of the agent's port-forward endpoint.
 */
final class AnchorPortForwardProtocol
{
    /** Replace every forward on the node (PUT, the full set as the body). */
    public const PORT_FORWARDS = '/api/v1/port-forwards';

    /** An agent that reports this can apply port forwards on its node. */
    public const CAPABILITY = 'networking.port_forwards';

    /**
     * An agent that reports this takes the public address a forward is for. One that doesn't
     * refuses the whole list over the field.
     */
    public const ADDRESS_CAPABILITY = 'networking.port_forwards.address';

    /** The agent refuses a longer list. */
    public const MAX_ENTRIES = 8192;

    public const TIMEOUT_SECONDS = 15;
}
