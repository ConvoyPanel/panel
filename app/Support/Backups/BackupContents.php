<?php

namespace App\Support\Backups;

use App\Support\ByteUnit;

/**
 * The disks a backup holds, read from the guest config inside it.
 *
 * Proxmox writes a `#qmdump#map:<slot>:<device>:<storage>:<format>:` line for every disk it
 * put in the archive. A disk marked `backup=0` is in the config without one, and a restore
 * leaves it out.
 */
final readonly class BackupContents
{
    /** Slots that hold a disk of the server's. The EFI and TPM volumes follow the guest. */
    public const DISK_SLOT = '/^(?:scsi|virtio|sata|ide)\d+$/';

    /**
     * @param  array<string, array{storage: string, volume: string, size: int}>  $disks  by slot
     */
    public function __construct(
        public array $disks,
        public ?string $bootSlot,
    ) {}

    public static function fromConfig(string $config): self
    {
        $values = self::valuesOf($config);
        $archived = [];

        foreach (self::linesOf($config) as $line) {
            if (preg_match('/^#qmdump#map:([^:]+):[^:]*:([^:]*):/', $line, $matches) === 1) {
                $archived[$matches[1]] = $matches[2];
            }
        }

        $disks = [];

        foreach (self::disksOf($values) as $slot => $disk) {
            if ($archived !== [] && ! array_key_exists($slot, $archived)) {
                continue;
            }

            if ($archived === [] && preg_match('/(?:^|,)backup=(?:0|no|off)(?:,|$)/', $values[$slot]) === 1) {
                continue;
            }

            $disks[$slot] = [...$disk, 'storage' => ($archived[$slot] ?? '') ?: $disk['storage']];
        }

        return new self($disks, self::bootSlotOf($values, $disks));
    }

    /**
     * The settings in an archive's config.
     *
     * @return array<string, string>
     */
    public static function valuesOf(string $config): array
    {
        $values = [];

        foreach (self::linesOf($config) as $line) {
            if (preg_match('/^([a-z]+\d*):\s*(.+)$/', $line, $matches) === 1) {
                $values[$matches[1]] = $matches[2];
            }
        }

        return $values;
    }

    /**
     * Snapshots follow the current config, each under its own header.
     *
     * @return list<string>
     */
    private static function linesOf(string $config): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $config) ?: [] as $line) {
            if (str_starts_with($line, '[')) {
                break;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The disks in a guest config, by slot: no CD drives, and no cloud-init drive, which is one.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, array{storage: string, volume: string, size: int}>
     */
    public static function disksOf(array $config): array
    {
        $disks = [];

        foreach ($config as $slot => $value) {
            if (! is_string($value)
                || preg_match(self::DISK_SLOT, $slot) !== 1
                || preg_match('/(?:^|,)media=cdrom(?:,|$)/', $value) === 1) {
                continue;
            }

            $volume = self::volumeOf($value);

            // Neither a storage's volume nor something a restore could put back: a device path.
            if (! str_contains($volume, ':')) {
                continue;
            }

            $size = preg_match('/(?:^|,)size=([^,]+)/', $value, $matches) === 1
                ? (int) ByteUnit::parseSize($matches[1])
                : 0;

            $disks[$slot] = ['storage' => explode(':', $volume, 2)[0], 'volume' => $volume, 'size' => $size];
        }

        return $disks;
    }

    /**
     * Volumes a guest owns but doesn't use, by their `unusedN` key.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    public static function unusedOf(array $config): array
    {
        return array_map(
            fn (mixed $value): string => self::volumeOf((string) $value),
            array_filter($config, fn (string $key): bool => preg_match('/^unused\d+$/', $key) === 1, ARRAY_FILTER_USE_KEY),
        );
    }

    /** The volume a config value names, without its options. */
    public static function volumeOf(string $value): string
    {
        $head = explode(',', $value)[0];

        return str_starts_with($head, 'file=') ? substr($head, 5) : $head;
    }

    /**
     * The disk the guest boots from: the first one in the boot order, else the largest.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, array{storage: string, volume: string, size: int}>  $disks
     */
    public static function bootSlotOf(array $config, array $disks): ?string
    {
        if (preg_match('/order=([^,]+)/', (string) ($config['boot'] ?? ''), $matches) === 1) {
            foreach (explode(';', $matches[1]) as $slot) {
                if (isset($disks[$slot])) {
                    return $slot;
                }
            }
        }

        if (isset($disks[$config['bootdisk'] ?? ''])) {
            return $config['bootdisk'];
        }

        uasort($disks, fn (array $a, array $b): int => $b['size'] <=> $a['size']);

        return array_key_first($disks);
    }
}
