<?php

namespace App\Enums\Server;

use function in_array;

/**
 * The SSH host keys the panel reads from a guest, in the order it lists them.
 *
 * DSA is left out. OpenSSH 9.8 dropped it, and a guest that still has a DSA key has one of
 * these as well.
 */
enum HostKeyType: string
{
    case ED25519 = 'ed25519';
    case ECDSA = 'ecdsa';
    case RSA = 'rsa';

    /** The file sshd keeps the public half in, e.g. `ssh_host_ed25519_key.pub`. */
    public function fileName(): string
    {
        return "ssh_host_{$this->value}_key.pub";
    }

    /** The type an OpenSSH algorithm name belongs to, e.g. `ecdsa-sha2-nistp384`. Null for any other. */
    public static function fromAlgorithm(string $algorithm): ?self
    {
        return match (true) {
            $algorithm === 'ssh-ed25519' => self::ED25519,
            in_array($algorithm, ['ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521'], true) => self::ECDSA,
            $algorithm === 'ssh-rsa' => self::RSA,
            default => null,
        };
    }
}
