<?php

namespace App\Support\Anchor;

/**
 * The certificate the panel serves when nothing else vouches for it: an
 * install with automatic HTTPS off, such as one on an IP address. Anchor
 * verifies the panel with the system CAs, so for such a panel the enrollment
 * command carries this certificate's fingerprint, which Anchor trusts as well
 * (`anchor enroll --panel-tls-sha256`).
 */
final class PanelCertificate
{
    /**
     * SHA-256 of the certificate as 64 hex digits, or null when the panel's
     * certificate comes from a CA or isn't readable here.
     */
    public static function fingerprint(): ?string
    {
        if (! config('convoy.panel_tls.self_served')) {
            return null;
        }

        $path = (string) config('convoy.panel_tls.certificate');
        $pem = is_readable($path) ? file_get_contents($path) : false;

        if ($pem === false || $pem === '') {
            return null;
        }

        $fingerprint = openssl_x509_fingerprint($pem, 'sha256');

        return is_string($fingerprint) ? strtolower($fingerprint) : null;
    }

    /**
     * What an enrollment command adds for this panel: the flag and its
     * fingerprint with a leading space, or nothing.
     */
    public static function enrollmentArgument(): string
    {
        $fingerprint = self::fingerprint();

        return $fingerprint === null ? '' : " --panel-tls-sha256 {$fingerprint}";
    }
}
