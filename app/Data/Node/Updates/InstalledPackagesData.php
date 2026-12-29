<?php

namespace App\Data\Node\Updates;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Data;

/** Which kernel and QEMU a host has. Null for what Proxmox doesn't say. */
class InstalledPackagesData extends Data
{
    private const QEMU_PACKAGE = 'pve-qemu-kvm';

    public function __construct(
        /** The kernel it was started with, such as `7.0.14-34`. */
        public ?string $kernelVersion,
        /** A newer one that is installed, and used after a restart. */
        public ?string $pendingKernelVersion,
        public ?string $qemuVersion,
    ) {}

    /** @param  array<int, array<string, mixed>>  $raw  from `/nodes/{node}/apt/versions` */
    public static function fromRaw(array $raw): self
    {
        $packages = collect($raw)->filter(fn (array $package): bool => ($package['CurrentState'] ?? null) === 'Installed');
        $running = self::kernelRelease((string) ($packages->firstWhere('Package', 'proxmox-ve')['RunningKernel'] ?? ''));
        $newest = self::newestKernel($packages);

        return new self(
            kernelVersion: $running,
            pendingKernelVersion: $running !== null && $newest !== null && version_compare($newest, $running, '>') ? $newest : null,
            qemuVersion: $packages->firstWhere('Package', self::QEMU_PACKAGE)['OldVersion'] ?? null,
        );
    }

    /**
     * Every kernel is a package named after its release, such as
     * `proxmox-kernel-7.0.14-36-pve-signed`, and a host boots the newest.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $packages
     */
    private static function newestKernel(Collection $packages): ?string
    {
        return $packages
            ->pluck('Package')
            ->map(fn (string $name): ?string => preg_match('/^(?:proxmox|pve)-kernel-(\d.*)$/', $name, $match) === 1
                ? self::kernelRelease($match[1])
                : null)
            ->filter()
            ->sort(version_compare(...))
            ->last();
    }

    /** `7.0.14-36` of `7.0.14-36-pve` or `7.0.14-36-pve-signed`. Null for anything else, such as a whole series. */
    private static function kernelRelease(string $release): ?string
    {
        return preg_match('/^(\d+\.\d+\.\d+-\d+)-pve(-signed)?$/', $release, $match) === 1 ? $match[1] : null;
    }
}
