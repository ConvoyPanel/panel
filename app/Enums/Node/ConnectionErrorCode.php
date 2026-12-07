<?php

namespace App\Enums\Node;

use Illuminate\Support\Str;

enum ConnectionErrorCode: string
{
    case TLS_ERROR = 'tls_error';
    case CONNECTION_REFUSED = 'connection_refused';
    case TIMEOUT = 'timeout';
    case DNS_ERROR = 'dns_error';
    case TOKEN_INVALID = 'token_invalid';
    case TOKEN_MISSING_PERMISSIONS = 'token_missing_permissions';
    /** The node has no agent the panel can reach its API through, or one that cannot carry the calls. */
    case AGENT_UNAVAILABLE = 'agent_unavailable';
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
        'certificate has expired' => self::TLS_ERROR,
        'TLS' => self::TLS_ERROR,
        'SSL' => self::TLS_ERROR,

        /** Broad network errors */
        'cURL error 28' => self::TIMEOUT,
        'hostname lookup' => self::DNS_ERROR,
        'Could not resolve host' => self::DNS_ERROR,
        'Connection refused' => self::CONNECTION_REFUSED,

        /** Token errors */
        'no such token' => self::TOKEN_INVALID,
        'invalid token value' => self::TOKEN_INVALID,
        'Permission check failed' => self::TOKEN_MISSING_PERMISSIONS,
    ];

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
