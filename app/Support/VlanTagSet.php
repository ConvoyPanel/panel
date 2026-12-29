<?php

namespace App\Support;

/**
 * The VLAN tags a VLAN-aware bridge lets through: Proxmox's `bridge_vids`,
 * such as `2 4 100-200`.
 *
 * Proxmox splits the list on spaces, commas and semicolons. The panel stores
 * and hands it out in one form, `2,4,100-200`, with ranges merged and sorted.
 */
final class VlanTagSet
{
    /** What Proxmox writes for a VLAN-aware bridge with no `bridge-vids` of its own. */
    public const DEFAULT = '2-4094';

    private const MIN = 1;

    private const MAX = 4094;

    /**
     * @param  list<array{int, int}>  $ranges  sorted, merged, inclusive
     */
    private function __construct(private array $ranges) {}

    public static function default(): self
    {
        return new self([[2, 4094]]);
    }

    /**
     * Unreadable entries are skipped. A list with nothing readable in it is
     * the default, the same as no list: a garbled value from Proxmox shouldn't
     * read as "this bridge carries nothing".
     */
    public static function parse(?string $list): self
    {
        $ranges = [];

        foreach (preg_split('/[\s,;]+/', trim((string) $list), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            if (! preg_match('/^(\d{1,4})(?:-(\d{1,4}))?$/', $entry, $match)) {
                continue;
            }

            $from = (int) $match[1];
            $to = isset($match[2]) ? (int) $match[2] : $from;

            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }

            $from = max($from, self::MIN);
            $to = min($to, self::MAX);

            if ($from <= $to) {
                $ranges[] = [$from, $to];
            }
        }

        if ($ranges === []) {
            return self::default();
        }

        return new self(self::merge($ranges));
    }

    public function contains(int $tag): bool
    {
        foreach ($this->ranges as [$from, $to]) {
            if ($tag >= $from && $tag <= $to) {
                return true;
            }
        }

        return false;
    }

    public function isDefault(): bool
    {
        return $this->toString() === self::DEFAULT;
    }

    public function toString(): string
    {
        return implode(',', array_map(
            fn (array $range): string => $range[0] === $range[1] ? (string) $range[0] : "{$range[0]}-{$range[1]}",
            $this->ranges,
        ));
    }

    /**
     * For messages: `2–4094`, `10, 20 and 100–200`.
     */
    public function describe(): string
    {
        $parts = array_map(
            fn (array $range): string => $range[0] === $range[1] ? (string) $range[0] : "{$range[0]}–{$range[1]}",
            $this->ranges,
        );

        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' and '.$last;
    }

    /**
     * @param  list<array{int, int}>  $ranges
     * @return list<array{int, int}>
     */
    private static function merge(array $ranges): array
    {
        usort($ranges, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];

        foreach ($ranges as [$from, $to]) {
            $last = array_key_last($merged);

            if ($last !== null && $from <= $merged[$last][1] + 1) {
                $merged[$last][1] = max($merged[$last][1], $to);
            } else {
                $merged[] = [$from, $to];
            }
        }

        return $merged;
    }
}
