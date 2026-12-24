<?php

namespace App\Enums\Node;

use App\Exceptions\Proxmox\RequestException;
use App\Support\Anchor\AnchorProtocol;
use App\Support\PanelNetwork;
use Illuminate\Support\Str;
use Throwable;

enum ConnectionErrorCode: string
{
    case TLS_ERROR = 'tls_error';
    /** The node's certificate is the right one, and past its last day. */
    case CERTIFICATE_EXPIRED = 'certificate_expired';
    case CONNECTION_REFUSED = 'connection_refused';
    /** The node's address is an IPv6 one and the panel has no IPv6. */
    case NO_IPV6 = 'no_ipv6';
    case TIMEOUT = 'timeout';
    case DNS_ERROR = 'dns_error';
    /**
     * The error message has Proxmox's words for an API token it doesn't know
     * ("no such token", "invalid token value"). Proxmox gives them with a
     * 401, which through Anchor is {@see self::ANCHOR_TOKEN_REJECTED} before
     * the message is read, so this only matches a message that arrived
     * without Anchor's reason header.
     */
    case TOKEN_INVALID = 'token_invalid';
    /**
     * Proxmox answered a call Anchor forwarded with a 401: it no longer
     * accepts the API token Anchor uses. Joining a cluster does this, since
     * the cluster's `token.cfg` replaces the node's own. Running the
     * enrollment command again gives Anchor a new token.
     */
    case ANCHOR_TOKEN_REJECTED = 'anchor_token_rejected';
    case TOKEN_MISSING_PERMISSIONS = 'token_missing_permissions';
    /** The node has no agent the panel can reach its API through, or one that cannot carry the calls. */
    case AGENT_UNAVAILABLE = 'agent_unavailable';
    /** The agent refused the panel's token because the node's clock is off. Tokens are good for two minutes. */
    case CLOCK_SKEW = 'clock_skew';
    /** The agent answered, but the Proxmox API on its node did not. */
    case PROXMOX_UNREACHABLE = 'proxmox_unreachable';
    case OTHER = 'other';

    /**
     * Checked in order. The agent's own failures come first: they quote the
     * error underneath, which would otherwise match a broader needle below
     * ("Connection refused" from pveproxy is not the agent refusing).
     */
    private const MAPPINGS = [
        /** Agent errors */
        'Anchor could not reach the Proxmox API' => self::PROXMOX_UNREACHABLE,
        "Anchor isn't installed" => self::AGENT_UNAVAILABLE,
        "can't carry Proxmox API calls" => self::AGENT_UNAVAILABLE,
        'Run the enrollment command' => self::AGENT_UNAVAILABLE,
        'invalid or expired session token' => self::AGENT_UNAVAILABLE,
        'not valid for this Anchor installation' => self::AGENT_UNAVAILABLE,

        /** TLS errors */
        'certificate has expired' => self::CERTIFICATE_EXPIRED,
        'TLS' => self::TLS_ERROR,
        'SSL' => self::TLS_ERROR,

        /** Broad network errors */
        'cURL error 28' => self::TIMEOUT,
        'hostname lookup' => self::DNS_ERROR,
        'Could not resolve host' => self::DNS_ERROR,
        'Connection refused' => self::CONNECTION_REFUSED,
        // cURL 8 calls a refused connection "Could not connect to server".
        'cURL error 7' => self::CONNECTION_REFUSED,

        /** Token errors */
        'no such token' => self::TOKEN_INVALID,
        'invalid token value' => self::TOKEN_INVALID,
        'Permission check failed' => self::TOKEN_MISSING_PERMISSIONS,
    ];

    /**
     * Classify a failed call. A 401 that Proxmox itself sent, which Anchor
     * marks with the reason header, always means Anchor's token: its wording
     * changes between Proxmox releases, and after a node joins a cluster it
     * matched none of the needles below.
     */
    public static function fromException(Throwable $exception): self
    {
        if ($exception instanceof RequestException
            && $exception->response->status() === 401
            && $exception->response->header(AnchorProtocol::PVE_REASON_HEADER) !== '') {
            return self::ANCHOR_TOKEN_REJECTED;
        }

        if ($exception instanceof RequestException && $exception->clockDifference() !== null) {
            return self::CLOCK_SKEW;
        }

        $error = self::classify($exception->getMessage());

        // cURL names the address it tried, without brackets.
        return $error === self::CONNECTION_REFUSED
            && preg_match('/Failed to connect to \[?[0-9a-f]*:[0-9a-f:]*:[0-9a-f]*\]? /i', $exception->getMessage()) === 1
            && ! PanelNetwork::hasIpv6()
                ? self::NO_IPV6
                : $error;
    }

    /** Whether the node was there and its certificate didn't pass. */
    public function isAboutTheCertificate(): bool
    {
        return $this === self::TLS_ERROR || $this === self::CERTIFICATE_EXPIRED;
    }

    public static function classify(string $message): self
    {
        foreach (self::MAPPINGS as $needle => $errorType) {
            if (Str::contains($message, $needle)) {
                return $errorType;
            }
        }

        return self::OTHER;
    }
}
