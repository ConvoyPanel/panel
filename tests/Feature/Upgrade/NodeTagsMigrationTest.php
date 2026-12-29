<?php

use App\Enums\Api\ApiKeyType;
use App\Models\Node;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('turns each node\'s location into a tag', function (): void {
    $migration = require database_path('migrations/2026_12_06_000000_replace_locations_with_node_tags.php');

    $tagged = Node::factory()->create();
    $untagged = Node::factory()->create();
    $token = User::factory()->create(['is_root_admin' => true])
        ->createToken('billing', ApiKeyType::APPLICATION, ['locations:read', 'nodes:read']);
    $role = DB::table('admin_roles')->insertGetId([
        'uuid' => Str::uuid()->toString(),
        'name' => 'Custom',
        'permissions' => json_encode(['locations.manage', 'nodes.read']),
        'is_system' => false,
        'is_superadmin' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration->down();

    $fra = DB::table('locations')->insertGetId(['short_code' => 'FRA 1']);
    $blank = DB::table('locations')->insertGetId(['short_code' => '---']);
    DB::table('nodes')->where('id', $tagged->id)->update(['location_id' => $fra]);
    DB::table('nodes')->where('id', $untagged->id)->update(['location_id' => $blank]);

    $migration->up();

    expect($tagged->fresh()->tags)->toBe(['fra-1'])
        ->and($untagged->fresh()->tags)->toBe([])
        ->and(json_decode(DB::table('admin_roles')->find($role)->permissions))->toBe(['nodes.read'])
        ->and($token->accessToken->fresh()->abilities)->toBe(['nodes:read']);
});
