<?php

namespace App\Services\Images;

use App\Exceptions\Http\RefusedException;
use App\Models\ImageUpload;
use App\Models\ISO;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage as Filesystem;

/**
 * Assembles a disk image or an ISO from the pieces it arrives in.
 *
 * Three constraints shape all of this and none of them are negotiable: the file
 * is measured in gigabytes, so it never exists in memory; the connection
 * carrying it will drop, so every byte already accepted has to still be there
 * afterwards; and the panel is the only thing that can say what the file
 * actually is, so the hash it reports is computed here rather than trusted from
 * whoever sent it.
 *
 * The result is an append-only partial file plus an offset in the database, and
 * the offset is authoritative. A client that lost track asks for it and carries
 * on from there, which is the whole of the resume protocol.
 */
class ChunkedUploadService
{
    /** Extensions a disk image may arrive under, and the format each means. */
    private const FORMATS = ['qcow2' => 'qcow2', 'img' => 'raw', 'raw' => 'raw'];

    /** The format of an upload for the ISO library. */
    public const ISO = 'iso';

    public function __construct(
        private ImageInspector $inspector,
        private ImageSourceResolver $resolver,
    ) {}

    /**
     * How much the client should send per request.
     *
     * The configured size, unless PHP itself would refuse it. `ValidatePostSize`
     * rejects any request whose `Content-Length` exceeds `post_max_size` --
     * PUT included -- and a stock php.ini sets that to 8M, which would make
     * every upload fail with a 413 nobody could read a cause out of. A megabyte
     * is held back for the headers and cookie that travel with the bytes.
     */
    public function chunkBytes(): int
    {
        $configured = (int) config('convoy.artifacts.upload_chunk_bytes', 16 * 1024 * 1024);
        $ceiling = $this->postMaxBytes();

        if ($ceiling <= 0) {
            return $configured;
        }

        return (int) min($configured, max($ceiling - 1024 * 1024, 1024 * 1024));
    }

    /**
     * `post_max_size` in bytes. Zero when PHP is not enforcing one.
     */
    private function postMaxBytes(): int
    {
        $value = trim((string) ini_get('post_max_size'));

        if ($value === '' || ! preg_match('/^(\d+)\s*([KMG])?$/i', $value, $matches)) {
            return 0;
        }

        return (int) $matches[1] * match (strtoupper($matches[2] ?? '')) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };
    }

    /**
     * The format a file name implies, or null if it is not a disk image.
     */
    public function formatFor(string $fileName): ?string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return self::FORMATS[$extension] ?? null;
    }

    public function begin(string $fileName, int $size, ?string $sha256, ?User $user): ImageUpload
    {
        $format = $this->formatFor($fileName) ?? throw RefusedException::unprocessable(
            'image_format_unsupported',
            __('A disk image must be a .qcow2, .img or .raw file.'),
        );

        return $this->open($fileName, $format, $size, $sha256, $user);
    }

    public function beginIso(string $fileName, int $size, ?string $sha256, ?User $user): ImageUpload
    {
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== self::ISO) {
            throw RefusedException::unprocessable('not_an_iso', __('The file must be an .iso file.'));
        }

        return $this->open($fileName, self::ISO, $size, $sha256, $user);
    }

    private function open(string $fileName, string $format, int $size, ?string $sha256, ?User $user): ImageUpload
    {
        $upload = ImageUpload::create([
            'user_id' => $user?->id,
            'file_name' => basename($fileName),
            'format' => $format,
            'expected_size' => $size,
            'expected_sha256' => $sha256 ? strtolower($sha256) : null,
            'received_bytes' => 0,
        ]);

        // Created empty up front so `append` never has to decide between
        // "nothing has arrived yet" and "the file went missing".
        $this->local()->put($upload->partialPath(), '');

        return $upload;
    }

    /**
     * Append one chunk, and answer with the new offset.
     *
     * The offset the client claims has to match the one on record. A mismatch
     * is not an error to paper over -- accepting a chunk at the wrong place
     * would produce a file that is the right length and the wrong bytes, and
     * nothing downstream would notice until a node failed to boot it.
     *
     * @param  resource  $stream
     */
    public function append(ImageUpload $upload, int $offset, $stream, ?int $length): int
    {
        if ($offset !== $upload->received_bytes) {
            throw RefusedException::conflict(
                'upload_offset_mismatch',
                __('This upload is at byte :received_bytes. Resume from there.', ['received_bytes' => $upload->received_bytes]),
            );
        }

        if (filled($length) && $offset + $length > $upload->expected_size) {
            throw RefusedException::unprocessable('upload_too_large', __('That chunk would take the upload past the size it was started with.'));
        }

        $path = $this->local()->path($upload->partialPath());
        $handle = fopen($path, 'ab');

        if ($handle === false) {
            throw RefusedException::conflict('upload_lost', __('The partial upload is no longer on disk. Start it again.'));
        }

        try {
            // Copied stream to stream: a chunk is tens of megabytes and the
            // file it joins is gigabytes, and neither belongs in memory.
            // One byte past what is left is enough to tell that a chunk sent without a length
            // is too long, without writing the rest of it.
            $written = (int) stream_copy_to_stream($stream, $handle, $upload->expected_size - $offset + 1);
        } finally {
            fclose($handle);
        }

        if ($offset + $written > $upload->expected_size) {
            $this->truncateTo($path, $offset);

            throw RefusedException::unprocessable('upload_too_large', __('That chunk would take the upload past the size it was started with.'));
        }

        // A dropped connection mid-chunk leaves a short write. Rolling it back
        // rather than recording it is what keeps the offset exact, and so what
        // makes resuming safe: the client re-sends one whole chunk, never a
        // sliver of one.
        if (filled($length) && $written !== $length) {
            $this->truncateTo($path, $offset);

            throw RefusedException::conflict(
                'upload_chunk_incomplete',
                __('That chunk arrived incomplete. Resume from byte :offset.', ['offset' => $offset]),
            );
        }

        // Said on the first chunk, not after gigabytes of something else.
        if ($upload->format === self::ISO && $offset === 0) {
            $this->assertDiscImage($upload, $path);
        }

        $upload->update(['received_bytes' => $offset + $written]);

        return $upload->received_bytes;
    }

    /**
     * Hash the assembled file, store it under its digest, and describe it.
     *
     * The response is the same shape the single-request upload returned, because
     * what the version form needs has not changed: where the file is, what it
     * hashes to, and the provisioned size that becomes the plan floor.
     *
     * @return array{path: string, sha256: string, size: int, virtual_size: int, format: string}
     */
    public function finish(ImageUpload $upload): array
    {
        $local = $this->local();
        $path = $local->path($upload->partialPath());
        $size = (int) @filesize($path);

        if ($size !== $upload->expected_size) {
            throw RefusedException::conflict('upload_incomplete', __('The upload is :size bytes and was started as :expected_size. Resume it before finishing.', ['size' => $size, 'expected_size' => $upload->expected_size]));
        }

        if ($upload->format === self::ISO) {
            $this->assertDiscImage($upload, $path, isWhole: true);
        }

        // Streamed, not read: `hash_file` walks the file in blocks, so a 10 GB
        // image costs no more memory than a 10 MB one.
        $sha256 = $this->inspector->sha256OfFile($path);

        if (filled($upload->expected_sha256) && ! hash_equals($upload->expected_sha256, $sha256)) {
            $this->discard($upload);

            throw RefusedException::unprocessable(
                'upload_checksum_mismatch',
                __('The assembled file does not match the checksum this upload was started with.'),
            );
        }

        // Named after the hash, like the copy that lands on a node: uploading
        // the same image twice costs one file, and a re-upload after a failed
        // version cannot leave an orphan under a different name.
        $stored = $upload->format === self::ISO
            ? ISO::uploadPath($sha256)
            : "image-{$sha256}.{$upload->format}";
        $artifacts = Filesystem::disk($this->resolver->diskName());

        // An ISO that isn't in the library is written again, so an old upload of it isn't pruned
        // while it's being added.
        $isUnused = $upload->format === self::ISO && ISO::query()->where('path', $stored)->doesntExist();

        if ($isUnused || ! $artifacts->exists($stored)) {
            $handle = fopen($path, 'rb');

            try {
                $artifacts->writeStream($stored, $handle);
            } finally {
                is_resource($handle) && fclose($handle);
            }
        }

        $virtualSize = $this->inspector->virtualSizeOfFile($path)
            // A raw image is its own virtual size; only qcow2 declares one.
            ?? $size;

        $this->discard($upload);

        return [
            'path' => $stored,
            'sha256' => $sha256,
            'size' => $size,
            'virtual_size' => $virtualSize,
            'format' => $upload->format,
        ];
    }

    private function assertDiscImage(ImageUpload $upload, string $path, bool $isWhole = false): void
    {
        if ($this->inspector->isDiscImage($path) ?? ! $isWhole) {
            return;
        }

        $this->discard($upload);

        throw RefusedException::unprocessable('not_an_iso', __('This file isn’t an ISO image.'));
    }

    public function discard(ImageUpload $upload): void
    {
        $this->local()->delete($upload->partialPath());

        $upload->delete();
    }

    /**
     * Sweep uploads nobody came back to finish.
     *
     * An abandoned upload is the expensive kind of leftover -- an unfinished
     * Windows image is several gigabytes of a disk that nothing references and
     * no screen lists.
     */
    public function pruneOlderThan(CarbonInterface $cutoff): int
    {
        return ImageUpload::where('updated_at', '<', $cutoff)
            ->get()
            ->each(fn (ImageUpload $upload) => $this->discard($upload))
            ->count();
    }

    private function truncateTo(string $path, int $offset): void
    {
        $handle = fopen($path, 'r+b');

        if ($handle === false) {
            return;
        }

        try {
            ftruncate($handle, $offset);
        } finally {
            fclose($handle);
        }
    }

    private function local()
    {
        return Filesystem::disk((string) config('convoy.artifacts.upload_disk', 'local'));
    }
}
