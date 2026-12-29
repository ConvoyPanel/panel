<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Presets had names and units of their own: MiB for most sizes, GiB for extra disks and MB/s for
 * the speed. They take the `limits` of a request to create a server, which is in bytes.
 */
return new class extends Migration
{
    private const MIB = 1024 ** 2;

    private const GIB = 1024 ** 3;

    private const MB = 1_000_000;

    /** What only moves into `limits`. */
    private const MOVED = ['cpu', 'network_interface_id', 'vlan_tag', 'addresses_ipv4_count', 'addresses_ipv6_count'];

    public function up(): void
    {
        $this->convert(function (array $settings) {
            $limits = array_intersect_key($settings, array_flip(self::MOVED));

            foreach (['memory', 'disk', 'bandwidth'] as $size) {
                if (isset($settings[$size])) {
                    $limits[$size] = $this->scale($settings[$size], self::MIB);
                }
            }

            if (isset($settings['speed_limit'])) {
                // Null is no limit there.
                $limits['speed_limit'] = (float) $settings['speed_limit'] === -1.0
                    ? null
                    : $this->scale($settings['speed_limit'], self::MB);
            }

            if (isset($settings['backup_count'])) {
                $limits['backups']['count'] = $settings['backup_count'];
            }

            if (isset($settings['backup_size'])) {
                $limits['backups']['size'] = $this->scale($settings['backup_size'], self::MIB);
            }

            if (! empty($settings['disks'])) {
                $limits['disks'] = array_map(
                    fn (array $disk): array => [...$disk, 'size' => $this->scale($disk['size'], self::GIB)],
                    $settings['disks'],
                );
            }

            $rest = array_diff_key($settings, array_flip([
                ...self::MOVED, 'memory', 'disk', 'bandwidth', 'speed_limit', 'backup_count', 'backup_size', 'disks',
            ]));

            return $limits === [] ? $rest : [...$rest, 'limits' => $limits];
        });
    }

    public function down(): void
    {
        $this->convert(function (array $settings) {
            $limits = $settings['limits'] ?? [];
            unset($settings['limits']);

            $settings = [...$settings, ...array_intersect_key($limits, array_flip(self::MOVED))];

            foreach (['memory', 'disk', 'bandwidth'] as $size) {
                if (isset($limits[$size])) {
                    $settings[$size] = $this->scale($limits[$size], 1 / self::MIB);
                }
            }

            if (array_key_exists('speed_limit', $limits)) {
                $settings['speed_limit'] = $limits['speed_limit'] === null ? -1 : $limits['speed_limit'] / self::MB;
            }

            if (isset($limits['backups']['count'])) {
                $settings['backup_count'] = $limits['backups']['count'];
            }

            if (isset($limits['backups']['size'])) {
                $settings['backup_size'] = $this->scale($limits['backups']['size'], 1 / self::MIB);
            }

            if (! empty($limits['disks'])) {
                $settings['disks'] = array_map(
                    fn (array $disk): array => [...$disk, 'size' => $this->scale($disk['size'], 1 / self::GIB)],
                    $limits['disks'],
                );
            }

            return $settings;
        });
    }

    /** -1 is no limit in either unit. */
    private function scale(int|float|string $value, int|float $factor): int
    {
        return (float) $value === -1.0 ? -1 : (int) round((float) $value * $factor);
    }

    private function convert(Closure $change): void
    {
        DB::table('server_presets')->orderBy('id')->each(function (object $preset) use ($change) {
            $settings = json_decode($preset->settings, true);

            if (is_array($settings)) {
                DB::table('server_presets')
                    ->where('id', $preset->id)
                    ->update(['settings' => json_encode($change($settings))]);
            }
        });
    }
};
