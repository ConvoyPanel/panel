<?php

namespace App\Services\Anchor;

use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\PanelKey;
use RuntimeException;

/**
 * The panel's identity: the Ed25519 key Anchor pins at enrollment and checks
 * every response against.
 *
 * The seed is kept in `storage/anchor/identity.key`, which the web, worker and
 * scheduler containers share. Whichever process needs it first creates it, and
 * the docker entrypoint does so at boot. A rotation keeps the new key in
 * `identity.next.key` until it becomes the current one.
 *
 * The primary key is the one new enrollment commands carry: the current key,
 * or the new one once a rotation has started. A response is signed with the
 * key the request names, so during a rotation every installation is answered
 * with the key it has pinned.
 */
class PanelIdentity
{
    public const KEY_FILE = 'identity.key';

    public const NEXT_KEY_FILE = 'identity.next.key';

    private ?PanelKey $current = null;

    private ?PanelKey $next = null;

    private bool $nextLoaded = false;

    public function __construct(private VouchedCertificates $certificates) {}

    public function current(): PanelKey
    {
        return $this->current ??= $this->read(self::KEY_FILE) ?? $this->create();
    }

    /** The key a pending rotation moves installations to. */
    public function next(): ?PanelKey
    {
        if (! $this->nextLoaded) {
            $this->next = $this->read(self::NEXT_KEY_FILE);
            $this->nextLoaded = true;
        }

        return $this->next;
    }

    public function primary(): PanelKey
    {
        return $this->next() ?? $this->current();
    }

    public function rotating(): bool
    {
        return $this->next() !== null;
    }

    /** The key with this id, if the panel holds it. */
    public function find(?string $keyId): ?PanelKey
    {
        if ($keyId === null || $keyId === '') {
            return null;
        }

        foreach ([$this->current(), $this->next()] as $key) {
            if ($key !== null && hash_equals($key->keyId(), $keyId)) {
                return $key;
            }
        }

        return null;
    }

    /** What signs the response to a request naming this key: that key if held, else the primary. */
    public function signerFor(?string $keyId): PanelKey
    {
        return $this->find($keyId) ?? $this->primary();
    }

    public function publicKey(): string
    {
        return $this->primary()->publicKeyBase64();
    }

    public function keyId(): string
    {
        return $this->primary()->keyId();
    }

    public function fingerprint(): string
    {
        return $this->primary()->fingerprint();
    }

    public function sign(string $message): string
    {
        return $this->primary()->sign($message);
    }

    /** What an enrolled host runs to pin the primary key without enrolling again. */
    public function pinCommand(): string
    {
        return 'anchor pin-panel-key '.$this->fingerprint();
    }

    /**
     * The identity document, and the `panel_identity` object of enroll and
     * heartbeat replies, for a response signed by `$signer`.
     *
     * @return array{version: int, key: array{id: string, public_key: string, fingerprint: string}, rotation: array<string, mixed>|null, certificates: list<array{sha256: string, names: list<string>, not_after: string|null}>}
     */
    public function document(PanelKey $signer): array
    {
        return [
            'version' => AnchorProtocol::IDENTITY_VERSION,
            'key' => $signer->describe(),
            'rotation' => null,
            'certificates' => $this->certificates->all(),
        ];
    }

    public function path(string $file): string
    {
        return rtrim((string) config('convoy.panel_identity.directory'), '/').'/'.$file;
    }

    private function forget(): void
    {
        $this->current = null;
        $this->next = null;
        $this->nextLoaded = false;
    }

    private function read(string $file): ?PanelKey
    {
        $path = $this->path($file);
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Couldn't read the panel key in {$path}. It must be readable by the user the panel runs as.");
        }

        return PanelKey::fromFile($contents);
    }

    /**
     * Makes the current key the first time it is needed. The web, worker and
     * scheduler containers start together, and whichever loses the race reads
     * the winner's key instead of writing its own.
     */
    private function create(): PanelKey
    {
        $this->createFile(self::KEY_FILE, PanelKey::generate());

        return $this->read(self::KEY_FILE)
            ?? throw new RuntimeException("Couldn't create the panel key in {$this->path(self::KEY_FILE)}.");
    }

    /**
     * Writes the key only if the file doesn't exist yet. The key goes into a
     * temporary file first and is linked into place, which fails when another
     * process got there first, so nobody ever reads a half-written key.
     */
    private function createFile(string $file, PanelKey $key): bool
    {
        $path = $this->path($file);
        $temporary = $this->temporary($key);

        try {
            if (@link($temporary, $path)) {
                return true;
            }

            clearstatcache(true, $path);

            if (file_exists($path)) {
                return false;
            }

            throw new RuntimeException("Couldn't create the panel key in {$path}.");
        } finally {
            @unlink($temporary);
        }
    }

    /** A file holding the key, mode 600, in the key directory. */
    private function temporary(PanelKey $key): string
    {
        $this->ensureDirectory();
        $temporary = $this->path('.identity-'.bin2hex(random_bytes(8)));
        $old = umask(0077);

        try {
            $handle = @fopen($temporary, 'x');

            if ($handle === false) {
                throw new RuntimeException("Couldn't write the panel key in {$this->path('')}. It must be writable by the user the panel runs as.");
            }

            fwrite($handle, $key->toFile());
            fflush($handle);
            fclose($handle);
            chmod($temporary, 0600);
        } finally {
            umask($old);
        }

        return $temporary;
    }

    private function ensureDirectory(): void
    {
        $directory = $this->path('');

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("Couldn't create {$directory} for the panel key.");
        }
    }
}
