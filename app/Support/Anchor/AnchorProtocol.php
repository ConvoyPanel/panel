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

    /** The installation sends its heartbeat when the panel asks for it at {@see CHECK_IN}. */
    public const CHECK_IN_CAPABILITY = 'config.check_in';

    public const CHECK_IN = '/api/v1/panel/check-in';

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

    /**
     * How long an accepted heartbeat token's `jti` is remembered, so a captured
     * token can't be sent again. Covers the token's two-minute life and the
     * clock leeway.
     */
    public const HEARTBEAT_JTI_TTL_SECONDS = 180;

    /**
     * The installation checks the panel's identity key: it verifies the
     * signature on every response and pins the key (`--panel-key`). Reported in
     * the enrollment report and heartbeats.
     */
    public const PANEL_IDENTITY_CAPABILITY = 'panel.identity';

    /** The oldest Anchor release that checks the panel's identity key. */
    public const PANEL_IDENTITY_ANCHOR_VERSION = '0.1.0-alpha.4';

    /** 16 fresh random bytes, hex, on every request; signed back in the response. */
    public const NONCE_HEADER = 'Convoy-Nonce';

    /** The id of the key the installation has pinned. Absent when it has none. */
    public const PANEL_KEY_HEADER = 'Convoy-Panel-Key';

    /** `v1 key=<key id> ts=<unix> sig=<base64url>` on every response. */
    public const SIGNATURE_HEADER = 'Convoy-Signature';

    /** The first line of the message a response signature covers. */
    public const RESPONSE_CONTEXT = 'convoy-anchor-response-v1';

    /** The first line of the statement that hands installations a new key. */
    public const ROTATION_CONTEXT = 'convoy-panel-key-rotation-v1';

    /** The version of the identity document and of the `panel_identity` object. */
    public const IDENTITY_VERSION = 1;
}
