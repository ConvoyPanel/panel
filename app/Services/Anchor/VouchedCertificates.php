<?php

namespace App\Services\Anchor;

use Illuminate\Support\Facades\Cache;
use OpenSSLCertificate;

/**
 * The TLS certificates the panel's key vouches for.
 *
 * Anchor accepts a certificate for the panel URL when a certificate authority
 * issued it for that name, or when its SHA-256 is in this list, signed by the
 * key Anchor pinned. That second rule is what lets an install on an IP
 * address, which no CA issues for, manage nodes, and what keeps a node that
 * still calls the IP address working once the panel serves a domain
 * certificate.
 */
class VouchedCertificates
{
    /** How long the leaf the panel's own web server presents is remembered. */
    private const SELF_LEAF_TTL_SECONDS = 600;

    /** How long a failed look at it is remembered, so a request isn't held up by a retry. */
    private const SELF_LEAF_FAILURE_TTL_SECONDS = 60;

    private const SELF_LEAF_TIMEOUT_SECONDS = 2;

    /**
     * Merged by fingerprint, in this order: the certificate the panel serves
     * itself, the one its web server presents for APP_DOMAIN, and any listed
     * in ANCHOR_VOUCHED_CERTIFICATES.
     *
     * @return list<array{sha256: string, names: list<string>, not_after: string|null}>
     */
    public function all(): array
    {
        $entries = [];

        foreach ([$this->selfServed(), $this->selfLeaf(), ...$this->configured()] as $entry) {
            if ($entry !== null && ! isset($entries[$entry['sha256']])) {
                $entries[$entry['sha256']] = $entry;
            }
        }

        return array_values($entries);
    }

    /**
     * Whether the page an admin reads an enrollment command on came over a
     * connection a CA vouches for. When it didn't, the browser showed a
     * warning that was clicked through, and the key in the command is worth
     * comparing with `convoy panel-key` on the panel's host.
     */
    public function panelIsCaVerified(): bool
    {
        $url = (string) config('app.url');
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');

        return str_starts_with(strtolower($url), 'https://')
            && ! config('convoy.panel_identity.self_served')
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /**
     * `storage/tls/panel.crt`, which the panel serves with automatic HTTPS
     * off. docker/entrypoint.d/4-convoy-tls.sh keeps it the same across
     * upgrades.
     *
     * @return array{sha256: string, names: list<string>, not_after: string|null}|null
     */
    private function selfServed(): ?array
    {
        if (! config('convoy.panel_identity.self_served')) {
            return null;
        }

        $path = (string) config('convoy.panel_identity.certificate');
        $pem = is_readable($path) ? @file_get_contents($path) : false;

        if (! is_string($pem) || $pem === '') {
            return null;
        }

        $certificate = @openssl_x509_read($pem);

        return $certificate === false ? null : self::describe($certificate);
    }

    /**
     * The leaf the panel's web server presents for APP_DOMAIN, read with a
     * handshake to itself. With automatic HTTPS on, this is the CA-issued
     * certificate for the domain, which a node still calling the panel's IP
     * address can only accept because the key vouches for it. Nothing is
     * listening where tests and `php artisan serve` run, and then there is no
     * entry.
     *
     * @return array{sha256: string, names: list<string>, not_after: string|null}|null
     */
    private function selfLeaf(): ?array
    {
        $address = (string) config('convoy.panel_identity.self_address');
        $domain = $this->domain();

        if ($address === '' || $domain === '') {
            return null;
        }

        $key = 'anchor:panel-identity:self-leaf:'.sha1($address.'|'.$domain);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached['entry'] ?? null;
        }

        $entry = $this->handshake($address, $domain);
        Cache::put(
            $key,
            ['entry' => $entry],
            $entry === null ? self::SELF_LEAF_FAILURE_TTL_SECONDS : self::SELF_LEAF_TTL_SECONDS,
        );

        return $entry;
    }

    /** @return array{sha256: string, names: list<string>, not_after: string|null}|null */
    private function handshake(string $address, string $domain): ?array
    {
        $isIp = filter_var(trim($domain, '[]'), FILTER_VALIDATE_IP) !== false;

        $context = stream_context_create(['ssl' => [
            // Whatever it presents is what Anchor is shown, trusted or not.
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'capture_peer_cert' => true,
            // SNI can't carry an address. The web server falls back to
            // APP_DOMAIN's certificate (default_sni in compose.yml).
            'SNI_enabled' => ! $isIp,
            'peer_name' => trim($domain, '[]'),
        ]]);

        $socket = @stream_socket_client(
            'ssl://'.$address,
            $errorCode,
            $errorMessage,
            self::SELF_LEAF_TIMEOUT_SECONDS,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($socket === false) {
            return null;
        }

        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);

        return $certificate instanceof OpenSSLCertificate ? self::describe($certificate) : null;
    }

    /**
     * ANCHOR_VOUCHED_CERTIFICATES: SHA-256 fingerprints, comma-separated, in
     * hex with or without colons, for a proxy of the admin's own with a
     * certificate no CA issued.
     *
     * @return list<array{sha256: string, names: list<string>, not_after: null}>
     */
    private function configured(): array
    {
        $entries = [];

        foreach (explode(',', (string) config('convoy.panel_identity.vouched')) as $fingerprint) {
            $hex = strtolower(str_replace([':', ' '], '', trim($fingerprint)));

            if (preg_match('/^[0-9a-f]{64}$/', $hex) === 1) {
                $entries[] = ['sha256' => $hex, 'names' => [], 'not_after' => null];
            }
        }

        return $entries;
    }

    private function domain(): string
    {
        $domain = (string) config('convoy.panel_identity.domain');

        return $domain !== '' ? $domain : (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    }

    /**
     * The certificate's SHA-256 over its DER, the DNS names and addresses it
     * is for, and when it expires.
     *
     * @return array{sha256: string, names: list<string>, not_after: string|null}|null
     */
    public static function describe(OpenSSLCertificate $certificate): ?array
    {
        $fingerprint = openssl_x509_fingerprint($certificate, 'sha256');
        $parsed = openssl_x509_parse($certificate);

        if (! is_string($fingerprint) || ! is_array($parsed)) {
            return null;
        }

        $expires = $parsed['validTo_time_t'] ?? null;

        return [
            'sha256' => strtolower($fingerprint),
            'names' => self::names((string) ($parsed['extensions']['subjectAltName'] ?? '')),
            'not_after' => is_int($expires) ? gmdate('Y-m-d\TH:i:s\Z', $expires) : null,
        ];
    }

    /**
     * The entries of a subjectAltName as OpenSSL prints it
     * (`DNS:example.com, IP Address:203.0.113.5`). Addresses are written the
     * usual way, since OpenSSL spells out every group of an IPv6 address.
     *
     * @return list<string>
     */
    private static function names(string $san): array
    {
        $names = [];

        foreach (array_filter(array_map('trim', explode(',', $san))) as $entry) {
            if (str_starts_with($entry, 'DNS:')) {
                $names[] = substr($entry, 4);
            } elseif (str_starts_with($entry, 'IP Address:')) {
                $address = substr($entry, 11);
                $packed = @inet_pton($address);
                $names[] = $packed === false ? strtolower($address) : (string) inet_ntop($packed);
            }
        }

        return array_values(array_unique($names));
    }
}
