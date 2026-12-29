<?php

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\ImageGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Relay;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Str;

/*
 * Postgres refuses to compare a bigint, boolean, uuid, inet or timestamp column
 * with text it can't convert, so these filters failed the request with a 500
 * when given one. A value the column can't hold is refused: an empty list would
 * read as "there are none".
 */

/** Text that no typed column can hold, as `filter[...]=` sends it. */
dataset('junk', [
    'a word' => 'abc',
    'past the bigint range' => '99999999999999999999',
    'a decimal' => '1.5',
    'a boolean' => 'true',
    'a list with junk' => '1x,2y',
]);

it('refuses junk in an ID filter', function (string $url, string $filter, string $junk): void {
    [, $node] = createServerModel();
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach(NetworkInterface::factory()->for($node)->create());
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
    Audit::record(AuditEvent::ADMIN_NODE_UPDATED, subject: $node, actor: admin());

    $url = strtr($url, ['{node}' => $node->id, '{group}' => $group->id, '{block}' => $block->id]);

    $this->actingAs(admin())
        ->getJson("{$url}?filter[{$filter}]=".urlencode($junk))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrorFor("filter.{$filter}");
})->with([
    'audit actor' => ['/api/admin/audit-logs', 'actor_id'],
    'audit subject' => ['/api/admin/audit-logs', 'subject_id'],
    'audit token' => ['/api/admin/audit-logs', 'api_token_id'],
    'audit batch' => ['/api/admin/audit-logs', 'batch'],
    'audit since' => ['/api/admin/audit-logs', 'since'],
    'audit until' => ['/api/admin/audit-logs', 'until'],
    'user ID' => ['/api/admin/users', 'id'],
    'user role' => ['/api/admin/users', 'admin_role_id'],
    'server node' => ['/api/admin/servers', 'node_id'],
    'server owner' => ['/api/admin/servers', 'user_id'],
    'node ID' => ['/api/admin/nodes', 'id'],
    'node relay' => ['/api/admin/nodes', 'relay_id'],
    'node enrollment key' => ['/api/admin/nodes', 'agent_enrollment_key_id'],
    'node address server' => ['/api/admin/nodes/{node}/addresses', 'server_id'],
    'pool node' => ['/api/admin/address-block-groups', 'node_id'],
    'pool interface node' => ['/api/admin/address-block-groups/{group}/nodes', 'node_id'],
    'pool server node' => ['/api/admin/address-block-groups/{group}/compatible-servers', 'node_id'],
    'pool server owner' => ['/api/admin/address-block-groups/{group}/compatible-servers', 'user_id'],
    'block base IP' => ['/api/admin/address-block-groups/{group}/address-blocks', 'base_ip'],
    'block gateway' => ['/api/admin/address-block-groups/{group}/address-blocks', 'gateway'],
    'block prefix from' => ['/api/admin/address-block-groups/{group}/address-blocks', 'prefix_length_from'],
    'block prefix to' => ['/api/admin/address-block-groups/{group}/address-blocks', 'prefix_length_to'],
    'block address server' => ['/api/admin/address-block-groups/{group}/address-blocks/{block}/addresses', 'server_id'],
])->with('junk');

it('refuses an int column filter past its range', function (): void {
    $group = AddressBlockGroup::factory()->create();
    AddressBlock::factory()->for($group)->create(['prefix_length_from' => 24]);

    // Fits a bigint, not the integer column.
    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[prefix_length_from]=3000000000")
        ->assertJsonValidationErrorFor('filter.prefix_length_from');
});

it('refuses a list with junk in it, and takes an ID nothing has', function (): void {
    [$owner] = createServerModel();

    $this->actingAs(admin())
        ->getJson("/api/admin/servers?filter[user_id]={$owner->id},abc")
        ->assertJsonValidationErrors(['filter.user_id' => 'This filter takes a number.']);
    $this->getJson("/api/admin/servers?filter[user_id]={$owner->id},999999")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/admin/servers?filter[user_id]=999999')->assertOk()->assertJsonCount(0, 'data');
});

it('says which values a filter takes', function (string $url, string $filter, string $value, string $message): void {
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create();
    $webhook = Webhook::create(['url' => 'https://hooks.example.com', 'secret' => 'whsec_test', 'events' => ['server.ready']]);
    $url = strtr($url, [
        '{node}' => Node::factory()->create()->id, '{group}' => $group->id, '{block}' => $block->id, '{webhook}' => $webhook->uuid,
    ]);

    $this->actingAs(admin())
        ->getJson("/api/admin/{$url}?filter[{$filter}]={$value}")
        ->assertJsonValidationErrors(["filter.{$filter}" => $message]);
})->with([
    ['servers', 'status', 'nope', 'This filter takes ready, waiting, installing, migrating, restoring, deleting, failed, flagged, suspended.'],
    ['servers', 'status', 'ready,nope', 'This filter takes ready'],
    ['users', 'type', 'nope', 'This filter takes standard, guest.'],
    ['nodes', 'updates', 'nope', 'This filter takes anchor'],
    ['nodes', 'unlinked', 'maybe', 'This filter takes true, false.'],
    ['nodes/{node}/addresses', 'state', 'nope', 'This filter takes available, assigned, reserved.'],
    ['nodes/{node}/addresses', 'vlan_tag', '4095', 'This filter takes a VLAN tag from 1 to 4094.'],
    ['address-block-groups/addresses', 'ip', 'web', 'This filter takes an IP address, the start of one, or a network'],
    ['address-block-groups/{group}/address-blocks', 'version', '4', 'This filter takes ipv4, ipv6.'],
    ['address-block-groups/{group}/address-blocks/{block}/addresses', 'state', 'nope', 'This filter takes available, assigned, reserved, system.'],
    ['anchors/enrollment-keys', 'mode', 'nope', 'This filter takes agent, relay.'],
    ['anchors/enrollment-keys', 'usable', 'maybe', 'This filter takes true, false.'],
    ['audit-logs', 'subject_type', 'servers', "This filter takes a kind of record as an entry's subject names it, such as server or user."],
    ['audit-logs', 'since', 'yesterdayish', 'This filter takes a time in ISO 8601, such as 2026-12-01T10:00:00Z.'],
    ['webhooks/{webhook}/deliveries', 'status', 'nope', 'This filter takes pending, succeeded, failed.'],
    ['webhooks/{webhook}/deliveries', 'event', 'server.nope', 'This filter takes the name of an event, such as server.ready.'],
]);

it('filters the audit log by the kind of record, as its entries name it', function (): void {
    [, $node, $server] = createServerModel();
    $entry = Audit::record(AuditEvent::ADMIN_SERVER_UPDATED, subject: $server, actor: admin());
    Audit::record(AuditEvent::ADMIN_NODE_UPDATED, subject: $node, actor: admin());

    $type = collect($this->actingAs(admin())->getJson('/api/admin/audit-logs')->json('data'))->firstWhere('id', $entry->id)['subject']['type'];

    $this->getJson("/api/admin/audit-logs?filter[subject_type]={$type}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $entry->id);
    $this->getJson('/api/admin/audit-logs?filter[subject_type]=server,node')->assertJsonCount(2, 'data');
    // Of a record this version of the panel has no model for.
    $this->getJson('/api/admin/audit-logs?filter[subject_type]=location')->assertOk()->assertJsonCount(0, 'data');
});

it('takes a time as the answers write it, with the plus not encoded', function (): void {
    Audit::record(AuditEvent::ADMIN_NODE_UPDATED, subject: Node::factory()->create(), actor: admin());
    $at = $this->actingAs(admin())->getJson('/api/admin/audit-logs')->json('data.0.created_at');

    expect($at)->toEndWith('+00:00');
    $this->getJson("/api/admin/audit-logs?filter[since]={$at}&filter[until]={$at}")->assertOk()->assertJsonCount(1, 'data');
});

it('filters the audit log by actor, subject and batch', function (): void {
    $actor = admin();
    $node = Node::factory()->create();
    $entry = Audit::record(AuditEvent::ADMIN_NODE_UPDATED, subject: $node, actor: $actor);
    Audit::record(AuditEvent::ADMIN_NODE_UPDATED, subject: Node::factory()->create(), actor: admin());
    $batch = (string) Str::uuid();
    $entry->forceFill(['batch' => $batch])->save();

    foreach (["actor_id]={$actor->id}", "subject_id]={$node->id}", 'batch]='.strtoupper($batch)] as $filter) {
        $this->actingAs($actor)
            ->getJson("/api/admin/audit-logs?filter[{$filter}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $entry->id);
    }
});

it('filters a server\'s audit log by batch', function (): void {
    [$user, , $server] = createServerModel();
    $entry = Audit::record(AuditEvent::SERVER_POWER_SENT, subject: $server, actor: $user);
    Audit::record(AuditEvent::SERVER_POWER_SENT, subject: $server, actor: $user);
    $batch = (string) Str::uuid();
    $entry->forceFill(['batch' => $batch])->save();

    $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs?filter[batch]={$batch}")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs?filter[batch]=abc")
        ->assertJsonValidationErrors(['filter.batch' => 'This filter takes a UUID.']);
});

it('bounds the audit log by time, reading an offset into the app\'s timezone', function (): void {
    $node = Node::factory()->create();
    $early = Audit::record(AuditEvent::ADMIN_NODE_UPDATED, subject: $node, actor: admin());
    $late = Audit::record(AuditEvent::ADMIN_NODE_UPDATED, subject: $node, actor: admin());
    AuditLog::query()->whereKey($early->id)->update(['created_at' => '2026-12-01 09:00:00']);
    AuditLog::query()->whereKey($late->id)->update(['created_at' => '2026-12-01 11:00:00']);

    // 12:00 at +02:00 is 10:00 UTC.
    $this->actingAs(admin())
        ->getJson('/api/admin/audit-logs?filter[since]='.urlencode('2026-12-01T12:00:00+02:00'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $late->id);

    $this->actingAs(admin())
        ->getJson('/api/admin/audit-logs?filter[until]=2026-12-01T10:00:00Z')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $early->id);
});

it('filters image groups by visibility in any of the ways a boolean is written', function (string $value, int $count): void {
    ImageGroup::create(['name' => 'Staff', 'is_admin_only' => true]);
    ImageGroup::create(['name' => 'Everyone', 'is_admin_only' => false]);

    $this->actingAs(admin())
        ->getJson('/api/admin/image-groups?filter[is_admin_only]='.urlencode($value))
        ->assertOk()
        ->assertJsonCount($count, 'data');
})->with([
    'true' => ['true', 1],
    'false' => ['false', 1],
    '1' => ['1', 1],
    'no' => ['no', 1],
    'both' => ['true,false', 2],
]);

it('refuses what is not a boolean', function (string $value): void {
    $this->actingAs(admin())
        ->getJson('/api/admin/image-groups?filter[is_admin_only]='.urlencode($value))
        ->assertJsonValidationErrors(['filter.is_admin_only' => 'This filter takes true, false.']);
})->with(['maybe', '2', 'true,maybe']);

it('filters pools by a node one of its interfaces is on', function (): void {
    $node = Node::factory()->create();
    $attached = AddressBlockGroup::factory()->create();
    $attached->networkInterfaces()->attach(NetworkInterface::factory()->for($node)->create());
    AddressBlockGroup::factory()->create();

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups?filter[node_id]={$node->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $attached->id);
});

it('filters blocks by base IP and prefix length', function (): void {
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '2001:db8::',
        'gateway' => null,
        'prefix_length_from' => 120,
        'prefix_length_to' => 128,
    ]);
    AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    foreach (['base_ip]=2001:0db8:0:0:0:0:0:0', 'prefix_length_from]=120'] as $filter) {
        $this->actingAs(admin())
            ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[{$filter}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $block->id);
    }
});

it('lists the nodes without a relay when the relay filter is empty', function (): void {
    Node::factory()->create(['relay_id' => Relay::factory()->create()->id]);
    $direct = Node::factory()->create(['relay_id' => null]);

    $this->actingAs(admin())
        ->getJson('/api/admin/nodes?filter[relay_id]=')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $direct->id);
});

it('lists a block\'s unassigned addresses when the server filter is empty', function (): void {
    [, , $server] = createServerModel();
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
    Address::factory()->create(['address_block_id' => $block->id, 'ip' => '192.0.2.10', 'server_id' => $server->id]);
    $free = Address::factory()->create(['address_block_id' => $block->id, 'ip' => '192.0.2.20']);

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}/addresses?filter[server_id]=")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $free->id);
});

it('searches with a comma in the search as one term', function (string $url): void {
    User::factory()->create(['name' => 'Lovelace, Ada']);

    $this->actingAs(admin())
        ->getJson($url.'?filter[*]='.urlencode('Lovelace, Ada'))
        ->assertOk();
})->with([
    '/api/admin/users',
    '/api/admin/servers',
    '/api/admin/nodes',
    '/api/admin/address-block-groups',
    '/api/admin/audit-logs?filter[area]=admin.node,admin.user&x=',
]);

it('finds a user whose name has a comma in it', function (): void {
    $user = User::factory()->create(['name' => 'Lovelace, Ada']);
    User::factory()->create(['name' => 'Ada Byron']);

    $this->actingAs(admin())
        ->getJson('/api/admin/users?filter[*]='.urlencode('Lovelace, Ada'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $user->id);
});

it('finds what someone chose by all of it, with a comma in it or not', function (): void {
    $user = User::factory()->create(['name' => 'Lovelace, Ada', 'email' => '"a,b"@example.com', 'external_id' => 'a,b']);
    User::factory()->create(['name' => 'Ada Byron', 'email' => 'b@example.com', 'external_id' => 'b']);
    [, , $server] = createServerModel();
    $server->update(['external_id' => 'a,b']);
    [, , $other] = createServerModel();
    $other->update(['external_id' => 'b']);
    [, , $first] = createServerModel();
    $first->update(['external_id' => '1']);

    $found = fn (string $url, string $filter, string $value, string $key = 'id') => $this->actingAs(admin())
        ->getJson("/api/admin/{$url}?filter[{$filter}]=".urlencode($value))
        ->assertOk()
        ->json("data.*.{$key}");

    foreach (['external_id' => 'a,b', 'email' => '"A,B"@example.com', 'name' => 'lovelace, a'] as $filter => $value) {
        expect($found('users', $filter, $value))->toBe([$user->id], $filter);
    }

    foreach (['servers' => 'uuid', 'servers/bandwidth' => 'uuid'] as $url => $key) {
        expect($found($url, 'external_id', 'a,b', $key))->toBe([$server->uuid], $url)
            ->and($found($url, 'external_id', 'b,c'))->toBe([], $url)
            // `true` used to be read as a boolean, and found the server with the ID 1.
            ->and($found($url, 'external_id', 'true'))->toBe([], $url);
    }
});

it('takes several external IDs one by one', function (): void {
    foreach (['a', 'b', 'a,b'] as $id) {
        User::factory()->create(['external_id' => $id]);
    }

    $this->actingAs(admin())
        ->getJson('/api/admin/users?sort=id&filter[external_id][]=a&filter[external_id][]='.urlencode('a,b'))
        ->assertOk()
        ->assertJsonPath('data.*.external_id', ['a', 'a,b']);
});

it('finds a tag that looks like a boolean', function (): void {
    $node = Node::factory()->create(['tags' => ['true']]);
    Node::factory()->create(['tags' => ['1']]);

    $this->actingAs(admin())->getJson('/api/admin/nodes?filter[tags]=true')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$node->id]);
});

it('searches a pool\'s attached nodes with a comma in the search', function (): void {
    $group = AddressBlockGroup::factory()->create();

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/nodes?filter[*]=".urlencode('fra, nvme'))
        ->assertOk();
});

it('answers a search for an ID past the bigint range with nothing', function (): void {
    $this->actingAs(admin())
        ->getJson('/api/admin/users?filter[*]=99999999999999999999')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('reads a filter nested deeper than a list as a list', function (string $url): void {
    $this->actingAs(admin())
        ->getJson($url)
        ->assertOk();
})->with([
    '/api/admin/users?filter[name][a][b]=Ada',
    '/api/admin/users?filter[*][a][b]=Ada',
    '/api/admin/servers?filter[hostname][a][b]=web',
    '/api/admin/nodes?filter[tags][a][b]=fra',
    '/api/admin/audit-logs?filter[event][a][b]=admin.node.updated',
    '/api/admin/audit-logs?filter[area][a][b]=admin',
    '/api/admin/server-presets?filter[name][a][b]=small',
]);

it('ignores a node for the image schema that isn\'t an ID', function (string $nodeId): void {
    $this->actingAs(admin())
        ->getJson('/api/admin/images/schema?node_id='.urlencode($nodeId))
        ->assertOk()
        ->assertJsonPath('node_id', null);
})->with(['abc', '99999999999999999999']);
