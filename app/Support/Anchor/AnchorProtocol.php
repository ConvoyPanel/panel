<?php

namespace App\Support\Anchor;

use App\Models\Node;

/**
 * The panel's half of the Anchor protocol.
 *
 * A constant rather than a model member because three tables now carry an
 * installation, and the version the *panel* speaks is a property of the panel,
 * not of whichever row is being asked. It also keeps `STATUS_TTL_MINUTES` from
 * colliding with {@see Node::STATUS_TTL_MINUTES}, which answers a
 * different question -- whether the Proxmox API is responding, not whether the
 * agent is reporting in.
 */
final class AnchorProtocol
{
    public const VERSION = 1;

    /** How long a heartbeat stands for before an installation counts as gone. */
    public const STATUS_TTL_MINUTES = 5;

    /** The installation applies the settings a heartbeat reply hands it, and can serve TLS. */
    public const REMOTE_CONFIG_CAPABILITY = 'config.remote';

    /** The agent is serving HTTPS with the node's Proxmox certificate right now. */
    public const TLS_CAPABILITY = 'api.tls';

    /** The relay verifies an agent against the cluster CA a session hands it. */
    public const RELAY_CA_CAPABILITY = 'console.relay.ca';

    /** The agent forwards Proxmox API calls to its node, with a token it holds. */
    public const PVE_PROXY_CAPABILITY = 'pve.proxy';

    /**
     * `anchor enroll` answers `/health` on port 2115 while the panel handles the
     * enrollment, so the panel can check which address reaches the node before
     * it replies. Reported in the enrollment report only.
     */
    public const ENROLL_REACHABILITY_CAPABILITY = 'enroll.reachability';

    /** Where the agent takes Proxmox API calls. The Proxmox path follows it. */
    public const PVE_PROXY_PATH = '/api/v1/pve';

    /** Carries Proxmox's reason phrase on a response that came from Proxmox. */
    public const PVE_REASON_HEADER = 'Proxmox-Reason';

    /**
     * The audience of the token an installation signs each heartbeat with, so
     * the token is good for nothing else.
     */
    public const HEARTBEAT_AUDIENCE = 'anchor.heartbeat';
}
