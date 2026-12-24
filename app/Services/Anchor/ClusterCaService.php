<?php

namespace App\Services\Anchor;

use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Models\Node;
use App\Services\Proxmox\Node\ProxmoxCertificateClient;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;

/**
 * Keeps the cluster CA the panel holds for a node current.
 *
 * The agent reports the CA's fingerprint with each heartbeat. When it no
 * longer matches the saved CA, the panel asks for the new one and checks it
 * over a connection the saved CA still verifies: if Proxmox answers there
 * with the same fingerprint, the new CA is taken. Otherwise it is held for an
 * admin to approve, and the saved CA stays in use.
 *
 * A heartbeat only proves the agent's secret. Taking whatever CA one sends
 * would let someone holding a stolen secret, and in the path to the node,
 * have the panel trust a certificate of their own.
 */
class ClusterCaService
{
    public function __construct(private ProxmoxCertificateClient $certificates) {}

    /**
     * The SHA-256 fingerprint of the first certificate in `$pem`, written the
     * way Proxmox writes it (`AB:CD:...`). Null when it isn't a certificate.
     */
    public static function fingerprint(?string $pem): ?string
    {
        if (blank($pem) || ($certificate = @openssl_x509_read($pem)) === false) {
            return null;
        }

        $digest = openssl_x509_fingerprint($certificate, 'sha256');

        return $digest === false ? null : self::normalize($digest);
    }

    /** A fingerprint in Proxmox's form, however it was written. */
    public static function normalize(string $fingerprint): string
    {
        $hex = strtoupper((string) preg_replace('/[^0-9a-fA-F]/', '', $fingerprint));

        return implode(':', str_split($hex, 2));
    }

    /**
     * Acts on what a heartbeat reported: the fingerprint, and the CA itself
     * when the panel asked for it.
     *
     * @return bool Whether to ask the agent for the CA with its next heartbeat.
     */
    public function observe(Node $node, string $fingerprint, ?string $pem): bool
    {
        $fingerprint = self::normalize($fingerprint);

        // A node enrolled with a public certificate used to be saved without
        // its cluster's CA, which it needs once it goes back to the Proxmox
        // one. Where the panel verifies nothing it can't confirm a CA either.
        if (blank($node->tls_ca) && ! $node->should_verify_tls) {
            return false;
        }

        if (self::fingerprint($node->tls_ca) === $fingerprint) {
            // The cluster went back to the CA the panel has.
            if ($node->pending_tls_ca !== null) {
                $node->update(['pending_tls_ca' => null, 'pending_tls_ca_at' => null]);
            }

            return false;
        }

        if (self::fingerprint($node->pending_tls_ca) === $fingerprint) {
            return false;
        }

        if ($pem === null || self::fingerprint($pem) !== $fingerprint) {
            return true;
        }

        $properties = [
            'name' => $node->name,
            'previous_fingerprint' => self::fingerprint($node->tls_ca),
            'fingerprint' => $fingerprint,
        ];

        if ($this->savedCaConfirms($node, $fingerprint)) {
            $node->update(['tls_ca' => $pem, 'pending_tls_ca' => null, 'pending_tls_ca_at' => null]);
            Audit::record(AuditEvent::ADMIN_NODE_CLUSTER_CA_UPDATED, subject: $node, properties: $properties);

            return false;
        }

        // Nothing was replaced, so there is nothing for an admin to approve.
        if (blank($node->tls_ca)) {
            return false;
        }

        $node->update(['pending_tls_ca' => $pem, 'pending_tls_ca_at' => now()]);
        Audit::record(AuditEvent::ADMIN_NODE_CLUSTER_CA_HELD, subject: $node, properties: $properties);

        return false;
    }

    /** Trusts the CA held for `$node` from now on. */
    public function approve(Node $node): void
    {
        if ($node->pending_tls_ca === null) {
            throw RefusedException::conflict('no_certificate_waiting', __('This node has no new certificate authority waiting.'));
        }

        $properties = [
            'name' => $node->name,
            'previous_fingerprint' => self::fingerprint($node->tls_ca),
            'fingerprint' => self::fingerprint($node->pending_tls_ca),
        ];

        $node->update(['tls_ca' => $node->pending_tls_ca, 'pending_tls_ca' => null, 'pending_tls_ca_at' => null]);

        Audit::record(AuditEvent::ADMIN_NODE_CLUSTER_CA_APPROVED, subject: $node, properties: $properties);
    }

    /**
     * Whether Proxmox reports `$fingerprint` for the cluster CA over a
     * connection the panel already trusts, whatever the node's own TLS setting.
     *
     * Only at the agent's own address: an override points at the operator's
     * proxy, whose certificate says nothing about the cluster.
     */
    private function savedCaConfirms(Node $node, string $fingerprint): bool
    {
        if (! $node->agentUrlIsDerived()) {
            return false;
        }

        $verified = clone $node;
        $verified->should_verify_tls = true;

        try {
            $reported = $this->certificates->setNode($verified)->getClusterCaFingerprint();
        } catch (RequestException|ConnectionException|TransferException|AgentUnavailableException) {
            return false;
        }

        return $reported !== null && self::normalize($reported) === $fingerprint;
    }
}
