<?php

use App\Models\Address;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\PortForward;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
 * A list asks the database the same number of questions however many rows it has.
 */

/** The queries a GET runs, each with how often it ran. */
function queriesFor(string $url, User $user): array
{
    test()->actingAs($user);
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->getJson($url)->assertOk();
    DB::disableQueryLog();

    return array_count_values(array_map(
        fn (string $query): ?string => preg_replace('/ in \([^)]*\)/', ' in (…)', $query),
        array_column(DB::getQueryLog(), 'query'),
    ));
}

it('lists servers without a query per server', function (string $url, Closure $viewer) {
    $owner = User::factory()->create();
    $node = Node::factory()->create();
    $node->storages()->attach(Storage::factory()->create());
    $viewer = $viewer($owner);

    $interface = NetworkInterface::create([
        'node_id' => $node->id,
        'name' => 'natnet',
        'sdn_zone' => 'natnet',
        'public_address' => '93.184.216.34',
        'port_forward_start' => 20000,
        'port_forward_end' => 20099,
    ]);
    $create = fn (int $count) => Server::factory()->count($count)
        ->for($owner, 'user')->for($node)
        ->has(Address::factory()->ipv6()->count(2), 'addresses')
        ->create(['network_interface_id' => $interface->id])
        ->each(fn (Server $server) => PortForward::create([
            'server_id' => $server->id,
            'protocol' => 'tcp',
            'public_port' => 20000 + $server->id,
            'private_port' => 22,
        ]));

    $create(1);
    queriesFor($url, $viewer);
    $one = queriesFor($url, $viewer);
    $create(9);
    $ten = queriesFor($url, $viewer);

    expect(array_diff_assoc($ten, $one))->toBe([]);
})->with([
    'admin' => ['/api/admin/servers', fn (): User => admin()],
    'client' => ['/api/client/v1/servers', fn (User $owner): User => $owner],
]);

it('says for each server whether its node has a storage for backups', function () {
    $owner = User::factory()->create();
    foreach (['images,backup', 'images'] as $i => $contents) {
        $node = Node::factory()->create();
        Server::factory()->count(2)->for($owner, 'user')->for($node)->create(['name' => "node-{$i}"]);
        $node->storages()->attach(Storage::factory()->create(['pve_content' => $contents]));
    }

    $rows = $this->actingAs(admin())->getJson('/api/admin/servers')->assertOk()->json('data');

    expect(collect($rows)->groupBy('name')->map(fn ($servers) => $servers->pluck('has_backup_storage')->all())->all())
        ->toEqualCanonicalizing(['node-0' => [true, true], 'node-1' => [false, false]]);
});
