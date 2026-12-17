<?php

namespace App\Data\Server;

use App\Enums\Server\HostKeyType;
use App\Support\SshPublicKey;
use Spatie\LaravelData\Data;

/**
 * One of a guest's SSH host keys.
 */
class ServerHostKeyData extends Data
{
    public function __construct(
        public HostKeyType $type,
        public int $bits,
        /** As `ssh-keygen -l` prints it, e.g. `SHA256:I1QK8qn9TGsbxuJmIH2Ss1P8UJOy3+nJFA0h/Ai9JtQ`. */
        public string $fingerprint,
        /** `<algorithm> <base64>`, without the comment, ready for a `known_hosts` line. */
        public string $publicKey,
    ) {}

    public static function fromKey(SshPublicKey $key): self
    {
        return new self(
            type: $key->type,
            bits: $key->bits,
            fingerprint: $key->fingerprint(),
            publicKey: $key->line(),
        );
    }
}
