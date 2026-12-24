<?php

namespace App\Data\Server\Proxmox\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\LaravelData\Data;

class BackupData extends Data
{
    public function __construct(
        public string $volumeId,
        /**
         * What follows `backup/` in the volume ID: a file's name, or the snapshot's whole path
         * on a Proxmox Backup Server, such as `vm/100/2026-12-24T03:00:05Z`.
         */
        public string $filename,
        public string $format,
        public int $size,
        public ?CarbonImmutable $createdAt,
        public ?int $vmid,
        public ?string $parent,
        public ?string $notes,
        public bool $isProtected,
        public ?int $used,
        // The key's fingerprint, or `1` when the storage doesn't know it.
        public ?string $encrypted,
    ) {}

    public static function fromRaw(array $raw): self
    {
        $volumeId = (string) Arr::get($raw, 'volid');
        $createdAt = Arr::get($raw, 'ctime');

        return new self(
            volumeId: $volumeId,
            filename: Str::after($volumeId, ':backup/'),
            format: (string) Arr::get($raw, 'format'),
            // Storage plugins may leave out what they can't know.
            size: (int) (Arr::get($raw, 'size') ?? Arr::get($raw, 'approximate-size')),
            createdAt: $createdAt === null ? null : CarbonImmutable::createFromTimestampUTC((int) $createdAt),
            vmid: Arr::get($raw, 'vmid'),
            parent: Arr::get($raw, 'parent'),
            notes: Arr::get($raw, 'notes'),
            isProtected: (bool) Arr::get($raw, 'protected'),
            used: Arr::get($raw, 'used'),
            encrypted: Arr::get($raw, 'encrypted'),
        );
    }

    /** An archive by its name alone, for a storage that doesn't list it. */
    public static function named(string $storage, string $filename): self
    {
        return self::fromRaw(['volid' => "{$storage}:backup/{$filename}"]);
    }

    /** The VMID in an archive's name, which a server keeps none of when it moves. */
    public static function vmidOf(string $filename): ?int
    {
        return preg_match('/^(?:vzdump-[a-z]+-(\d+)-|[a-z]+\/(\d+)\/)/', $filename, $matches) === 1
            ? (int) ($matches[2] ?? $matches[1])
            : null;
    }

    public function storage(): string
    {
        return Str::before($this->volumeId, ':');
    }

    /** Whether it is on a backup server, which keeps data that several backups have in common once. */
    public function isDeduplicated(): bool
    {
        return str_starts_with($this->format, 'pbs-');
    }

    /**
     * Whether the archive is whole. A backup server lists a snapshot that is still being written,
     * or that broke off, without a size, which Proxmox reports as one byte.
     */
    public function isComplete(): bool
    {
        return ! $this->isDeduplicated() || $this->size > 1;
    }
}
