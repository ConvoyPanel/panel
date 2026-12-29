<?php

use App\Models\ServerPreset;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->migration = require database_path('migrations/2026_12_24_600005_give_presets_the_limits_of_new_servers.php');
    $this->saved = function (array $settings) {
        $preset = ServerPreset::factory()->create();
        DB::table('server_presets')->where('id', $preset->id)->update(['settings' => json_encode($settings)]);

        return $preset;
    };
});

it('gives saved presets the names and units of a new server, and back', function (array $before, array $after): void {
    $preset = ($this->saved)($before);

    $this->migration->up();
    expect($preset->fresh()->settings)->toEqual($after);

    $this->migration->down();
    expect($preset->fresh()->settings)->toEqual($before);
})->with([
    'everything' => [
        [
            'node_id' => 3, 'tags' => ['nomail'], 'storage_id' => 4, 'cpu' => 2, 'memory' => 2048, 'disk' => 20480,
            'bandwidth' => 1048576, 'speed_limit' => 125, 'backup_count' => 3, 'backup_size' => 40960,
            'disks' => [['storage_id' => 4, 'size' => 25]], 'network_interface_id' => 5, 'vlan_tag' => 10,
            'addresses_ipv4_count' => 1, 'addresses_ipv6_count' => 0, 'image_uuid' => 'image', 'should_start_on_completion' => false,
        ],
        [
            'node_id' => 3, 'tags' => ['nomail'], 'storage_id' => 4, 'image_uuid' => 'image', 'should_start_on_completion' => false,
            'limits' => [
                'cpu' => 2, 'memory' => 2 * 1024 ** 3, 'disk' => 20 * 1024 ** 3, 'bandwidth' => 1024 ** 4, 'speed_limit' => 125_000_000,
                'backups' => ['count' => 3, 'size' => 40 * 1024 ** 3],
                'disks' => [['storage_id' => 4, 'size' => 25 * 1024 ** 3]], 'network_interface_id' => 5, 'vlan_tag' => 10,
                'addresses_ipv4_count' => 1, 'addresses_ipv6_count' => 0,
            ],
        ],
    ],
    'no limits' => [
        ['bandwidth' => -1, 'speed_limit' => -1, 'backup_count' => -1, 'backup_size' => -1],
        ['limits' => ['bandwidth' => -1, 'speed_limit' => null, 'backups' => ['count' => -1, 'size' => -1]]],
    ],
    'no backups' => [['backup_count' => 0, 'backup_size' => 0], ['limits' => ['backups' => ['count' => 0, 'size' => 0]]]],
    'a speed with decimals' => [['speed_limit' => 1.5], ['limits' => ['speed_limit' => 1_500_000]]],
    'only a node' => [['node_tags' => []], ['node_tags' => []]],
]);
