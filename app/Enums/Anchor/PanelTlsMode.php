<?php

namespace App\Enums\Anchor;

/**
 * How an installation's last connection to the panel was verified, as its
 * heartbeat reports it.
 */
enum PanelTlsMode: string
{
    /** A certificate authority issued the panel's certificate for the panel URL. */
    case CA = 'ca';
    /** The panel's key vouches for the certificate. No CA does. */
    case PINNED = 'pinned';
    /** Verification is off in anchor.toml (`tls_verify = false`). */
    case OFF = 'off';
    /** The panel URL is plain HTTP. */
    case PLAIN = 'plain';
}
