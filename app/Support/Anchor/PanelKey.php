<?php

namespace App\Support\Anchor;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * One Ed25519 key of the panel's identity, from its 32-byte seed.
 *
 * Anchor pins the fingerprint of the public key (`--panel-key sha256:<hex>`)
 * and names the key it pinned by its id, the first 16 hex digits of that
 * fingerprint. See PANEL-IDENTITY-PROTOCOL.md for the formats.
 */
final class PanelKey
{
    private readonly string $secretKey;

    private readonly string $publicKey;

    public function __construct(#[SensitiveParameter] string $seed)
    {
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new InvalidArgumentException('A panel key seed is 32 bytes.');
        }

        $pair = sodium_crypto_sign_seed_keypair($seed);
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
    }

    /** The key in a key file: standard base64 of the seed. */
    public static function fromFile(#[SensitiveParameter] string $contents): self
    {
        $seed = base64_decode(trim($contents), true);

        if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new InvalidArgumentException('The panel key file does not hold a base64 32-byte seed.');
        }

        return new self($seed);
    }

    public static function generate(): self
    {
        return new self(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES));
    }

    /** What a key file holds: base64 of the seed and one newline. */
    public function toFile(): string
    {
        // libsodium's secret key is the seed followed by the public key.
        return base64_encode(substr($this->secretKey, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES))."\n";
    }

    /** The 32 raw bytes of the public key. */
    public function publicKey(): string
    {
        return $this->publicKey;
    }

    /** The public key as `anchor.toml` stores it: standard base64. */
    public function publicKeyBase64(): string
    {
        return base64_encode($this->publicKey);
    }

    /** `sha256:` and the hex SHA-256 of the raw public key. */
    public function fingerprint(): string
    {
        return 'sha256:'.hash('sha256', $this->publicKey);
    }

    /** The first 16 hex digits of the fingerprint. */
    public function keyId(): string
    {
        return substr(hash('sha256', $this->publicKey), 0, 16);
    }

    /** The detached 64-byte signature of the message. */
    public function sign(string $message): string
    {
        return sodium_crypto_sign_detached($message, $this->secretKey);
    }

    /** {@see sign()} as base64url without padding, as every signature travels. */
    public function signEncoded(string $message): string
    {
        return self::base64Url($this->sign($message));
    }

    public function verify(string $signature, string $message): bool
    {
        return strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $message, $this->publicKey);
    }

    /** The key's public half, as the identity document and replies name it. */
    public function describe(): array
    {
        return [
            'id' => $this->keyId(),
            'public_key' => $this->publicKeyBase64(),
            'fingerprint' => $this->fingerprint(),
        ];
    }

    public function is(?self $other): bool
    {
        return $other !== null && hash_equals($this->publicKey, $other->publicKey);
    }

    public static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
