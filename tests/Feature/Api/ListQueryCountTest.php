<?php

use App\Models\Node;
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
        fn (string $query) => preg_replace('/ in \([^)]*\)/', ' in (…)', $query),
        array_column(DB::getQueryLog(), 'query'),
    ));
}

it('lists servers without a query per server', function (string $url, Closure $viewer) {
    $owner = User::factory()->create();
    $node = Node::factory()->create();
    $node->storages()->attach(Storage::factory()->create());
    $viewer = $viewer($owner);

    Server::factory()->for($owner, 'user')->for($node)->create();
    queriesFor($url, $viewer);
    $one = queriesFor($url, $viewer);
    Server::factory()->count(9)->for($owner, 'user')->for($node)->create();
    $ten = queriesFor($url, $viewer);

    expect(array_diff_assoc($ten, $one))->toBe([]);
})->with([
    'admin' => ['/api/admin/servers', fn () => admin()],
    'client' => ['/api/client/servers', fn (User $owner) => $owner],
]);

it('says for each server whether its node has a storage for backups', function () {
    $owner = User::factory()->create();
    foreach (['images,backup', 'images'] as $i => $contents) {
        $node = Node::factory()->create();
        Server::factory()->count(2)->for($owner, 'user')->for($node)->create(['name' => "node-{$i}"]);
        $node->storages()->attach(Storage::factory()->create(['pve_content' => $contents]));
    }

    $rows = $this->actingAs(admin())->getJson('/api/admin/servers')->assertOk()->json('items');

    expect(collect($rows)->groupBy('name')->map(fn ($servers) => $servers->pluck('hasBackupStorage')->all())->all())
        ->toEqualCanonicalizing(['node-0' => [true, true], 'node-1' => [false, false]]);
});
