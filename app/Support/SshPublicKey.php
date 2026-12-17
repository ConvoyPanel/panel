<?php

namespace App\Support;

use App\Enums\Server\HostKeyType;

use function base64_decode;
use function base64_encode;
use function count;
use function hash;
use function ltrim;
use function ord;
use function preg_split;
use function rtrim;
use function str_ends_with;
use function strlen;
use function substr;
use function trim;
use function unpack;

/**
 * An OpenSSH public key line, `<algorithm> <base64> [comment]`, the way sshd writes its
 * `ssh_host_*_key.pub` files.
 *
 * Only the algorithms in {@see HostKeyType} parse. The blob is read as far as its size needs,
 * and the algorithm named inside it has to match the one in front of it, so a file whose two
 * halves disagree is refused instead of shown with the fingerprint of something else.
 */
final readonly class SshPublicKey
{
    /** Far more than any real key: a 16384-bit RSA key is about 2.8 KB of base64. */
    private const MAX_LINE_LENGTH = 16_384;

    private function __construct(
        public HostKeyType $type,
        public string $algorithm,
        /** The decoded key blob. */
        private string $blob,
        public int $bits,
    ) {}

    public static function parse(string $line): ?self
    {
        $line = trim($line);

        if ($line === '' || strlen($line) > self::MAX_LINE_LENGTH) {
            return null;
        }

        $fields = preg_split('/\s+/', $line);

        if ($fields === false || count($fields) < 2) {
            return null;
        }

        [$algorithm, $encoded] = $fields;
        $type = HostKeyType::fromAlgorithm($algorithm);
        $blob = base64_decode($encoded, true);

        if ($type === null || $blob === false) {
            return null;
        }

        $offset = 0;

        if (self::readString($blob, $offset) !== $algorithm) {
            return null;
        }

        $bits = match ($type) {
            HostKeyType::ED25519 => strlen(self::readString($blob, $offset) ?? '') === 32 ? 256 : null,
            HostKeyType::ECDSA => self::curveBits($algorithm, self::readString($blob, $offset)),
            HostKeyType::RSA => self::rsaBits($blob, $offset),
        };

        return $bits === null ? null : new self($type, $algorithm, $blob, $bits);
    }

    /** The fingerprint `ssh-keygen -l` prints: `SHA256:` and the unpadded base64 of the blob's digest. */
    public function fingerprint(): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $this->blob, true)), '=');
    }

    /** The key as one line, without the comment, as it goes into `known_hosts`. */
    public function line(): string
    {
        return $this->algorithm.' '.base64_encode($this->blob);
    }

    /**
     * An SSH wire-format string (RFC 4251): a big-endian uint32 length, then that many bytes.
     *
     * @phpstan-impure it moves `$offset` past what it read
     */
    private static function readString(string $blob, int &$offset): ?string
    {
        $header = strlen($blob) >= $offset + 4 ? unpack('N', substr($blob, $offset, 4)) : false;

        if ($header === false) {
            return null;
        }

        $length = (int) $header[1];
        $offset += 4;

        if (strlen($blob) < $offset + $length) {
            return null;
        }

        $value = substr($blob, $offset, $length);
        $offset += $length;

        return $value;
    }

    /** The curve inside an ECDSA blob has to be the one its algorithm names. */
    private static function curveBits(string $algorithm, ?string $curve): ?int
    {
        if ($curve === null || ! str_ends_with($algorithm, '-'.$curve)) {
            return null;
        }

        return match ($curve) {
            'nistp256' => 256,
            'nistp384' => 384,
            'nistp521' => 521,
            default => null,
        };
    }

    /** The bit length of the modulus, which follows the exponent in an RSA blob. */
    private static function rsaBits(string $blob, int $offset): ?int
    {
        if (self::readString($blob, $offset) === null) {
            return null;
        }

        // An mpint carries a leading zero byte when its top bit is set.
        $modulus = ltrim(self::readString($blob, $offset) ?? '', "\0");

        if ($modulus === '') {
            return null;
        }

        $bits = (strlen($modulus) - 1) * 8;

        for ($top = ord($modulus[0]); $top > 0; $top >>= 1) {
            $bits++;
        }

        return $bits;
    }
}
