<?php

use App\Enums\Api\ApiKeyType;
use App\Enums\Network\AddressState;
use App\Enums\Node\NodeStatus;
use App\Enums\Webhook\WebhookDeliveryStatus;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AdminRole;
use App\Models\Backup;
use App\Models\ISO;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\PersonalAccessToken;
use App\Models\Server;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Str;

/*
 * The tables send the id of the column they sort by, so each sort is checked by that name. Rows
 * without a value go last in both directions.
 */

/** The `$field` of each row a list returns, in order. */
function sorted(string $url, string $sort, string $field, ?User $as = null): array
{
    $separator = str_contains($url, '?') ? '&' : '?';

    return test()->actingAs($as ?? admin())
        ->getJson("{$url}{$separator}sort={$sort}")
        ->assertOk()
        ->json("data.*.{$field}");
}

describe('servers', function (): void {
    beforeEach(function (): void {
        $this->zoe = User::factory()->create(['name' => 'Zoe']);
        $this->adam = User::factory()->create(['name' => 'adam']);
        $east = Node::factory()->create(['display_name' => 'East']);
        $west = Node::factory()->create(['display_name' => 'west']);

        foreach ([
            ['bravo', 'one.test', $this->zoe, $west],
            ['Alpha', 'three.test', $this->adam, $west],
            ['charlie', 'two.test', $this->zoe, $east],
        ] as [$name, $hostname, $owner, $node]) {
            Server::factory()->for($owner, 'user')->for($node)->create(compact('name', 'hostname'));
        }
    });

    it('sorts the admin list', function (string $sort, array $expected): void {
        expect(sorted('/api/admin/servers', $sort, 'name'))->toBe($expected);
    })->with([
        'name' => ['name', ['Alpha', 'bravo', 'charlie']],
        'name, descending' => ['-name', ['charlie', 'bravo', 'Alpha']],
        'hostname' => ['hostname', ['bravo', 'Alpha', 'charlie']],
        'owner, ties by id' => ['owner', ['Alpha', 'bravo', 'charlie']],
        'owner, descending' => ['-owner', ['charlie', 'bravo', 'Alpha']],
        'node' => ['node', ['charlie', 'bravo', 'Alpha']],
    ]);

    it('sorts the owner\'s own list', function (string $sort, array $expected): void {
        expect(sorted('/api/client/v1/servers', $sort, 'name', $this->zoe))->toBe($expected);
    })->with([
        'name' => ['name', ['bravo', 'charlie']],
        'name, descending' => ['-name', ['charlie', 'bravo']],
        'hostname, descending' => ['-hostname', ['charlie', 'bravo']],
    ]);

    it('refuses a sort the list does not have', function (): void {
        $this->actingAs(admin())->getJson('/api/admin/servers?sort=user_id')->assertUnprocessable();
    });
});

describe('names', function (): void {
    it('sorts numbers by value and accents with their letter', function (string $sort, array $expected): void {
        foreach (['app 38', 'Zürich', 'app 4', 'Ángel', 'anna', 'zebra'] as $name) {
            Server::factory()->create(['name' => $name]);
        }

        expect(sorted('/api/admin/servers', $sort, 'name'))->toBe($expected);
    })->with([
        'ascending' => ['name', ['Ángel', 'anna', 'app 4', 'app 38', 'zebra', 'Zürich']],
        'descending' => ['-name', ['Zürich', 'zebra', 'app 38', 'app 4', 'anna', 'Ángel']],
    ]);

    it('takes names that differ only in case for the same, and goes by id', function (): void {
        $ids = collect(['anna', 'ANNA', 'Anna'])->map(fn (string $name) => Server::factory()->create(['name' => $name])->id);

        expect(sorted('/api/admin/servers', 'name', 'id'))->toBe($ids->all());
    });
});

describe('users', function (): void {
    it('come by name unless asked otherwise, each once', function (): void {
        $users = User::factory()->count(6)->sequence(['name' => 'anna adams'], ['name' => 'Anna Evans'], ['name' => 'Bo'])->create();
        $viewer = admin();
        $viewer->forceFill(['name' => 'Zoe'])->save();

        $names = [];
        $ids = [];
        foreach ([1, 2, 3, 4] as $page) {
            $rows = $this->actingAs($viewer)->getJson("/api/admin/users?per_page=2&page={$page}")->json('data');
            array_push($names, ...array_column($rows, 'name'));
            array_push($ids, ...array_column($rows, 'id'));
        }

        expect($names)->toBe(['anna adams', 'anna adams', 'Anna Evans', 'Anna Evans', 'Bo', 'Bo', 'Zoe'])
            ->and(array_unique($ids))->toHaveCount($users->count() + 1);
    });

    it('sorts by the name of the role, Superadmin first', function (string $sort): void {
        foreach (['Support', 'Billing', 'NOC 10', 'NOC 2'] as $name) {
            User::factory()->create(['name' => $name])
                ->forceFill(['admin_role_id' => (AdminRole::firstWhere('name', $name) ?? AdminRole::forceCreate(['name' => $name, 'permissions' => []]))->id])->save();
        }
        User::factory()->create(['name' => 'nobody']);
        $viewer = admin();
        $viewer->forceFill(['name' => 'Superadmin'])->save();

        expect(sorted('/api/admin/users', $sort, 'name', $viewer))
            ->toBe(['Superadmin', 'Billing', 'NOC 2', 'NOC 10', 'Support', 'nobody']);
    })->with(['is_root_admin', 'admin_role_id']);
});

it('sorts nodes', function (string $sort, array $expected): void {
    $node = fn (string $name, string $fqdn, int $memory, NodeStatus $status, int $checkedMinutesAgo) => Node::factory()
        ->create(['display_name' => $name, 'fqdn' => $fqdn, 'memory' => $memory * 1024 ** 2])
        ->forceFill(['status' => $status, 'status_checked_at' => now()->subMinutes($checkedMinutesAgo)])
        ->saveQuietly();

    $node('Alpha', 'c.test', 1000, NodeStatus::ONLINE, 0);
    $node('bravo', 'a.test', 4000, NodeStatus::UNREACHABLE, 0);
    // Last seen online, but too long ago to say.
    $node('charlie', 'b.test', 2000, NodeStatus::ONLINE, 60);

    // 50%, 25% and nothing.
    Server::factory()->for(Node::firstWhere('display_name', 'Alpha'))->create(['memory' => 500 * 1024 ** 2]);
    Server::factory()->for(Node::firstWhere('display_name', 'bravo'))->create(['memory' => 1000 * 1024 ** 2]);

    expect(sorted('/api/admin/nodes', $sort, 'display_name'))->toBe($expected);
})->with([
    'name' => ['display_name', ['Alpha', 'bravo', 'charlie']],
    'name, descending' => ['-display_name', ['charlie', 'bravo', 'Alpha']],
    'FQDN' => ['fqdn', ['bravo', 'charlie', 'Alpha']],
    'status, unreachable first' => ['status', ['bravo', 'charlie', 'Alpha']],
    'memory' => ['memory', ['charlie', 'bravo', 'Alpha']],
    'memory, descending' => ['-memory', ['Alpha', 'bravo', 'charlie']],
]);

describe('IPAM', function (): void {
    it('sorts block groups', function (string $sort, array $expected): void {
        [$half, $full, $sparse, $empty] = collect(['Half', 'full', 'sparse', 'empty'])
            ->map(fn (string $name) => AddressBlockGroup::factory()->create(['name' => $name]))
            ->all();
        $block = fn (AddressBlockGroup $group, string $ip, int $from) => AddressBlock::factory()->for($group)
            ->create(['base_ip' => $ip, 'gateway' => null, 'prefix_length_from' => $from, 'prefix_length_to' => 32]);

        // Two blocks of 4: 2 of the 6 usable are taken.
        $first = $block($half, '10.0.0.0', 30);
        $block($half, '10.0.1.0', 30);
        Address::factory()->for($first, 'addressBlock')->systemReserved()->count(2)->create();
        Address::factory()->for($first, 'addressBlock')->create(['state' => AddressState::Assigned]);
        Address::factory()->for($first, 'addressBlock')->create(['state' => AddressState::Reserved]);
        // On demand, so left out of the share.
        $onDemand = AddressBlock::factory()->ipv6()->for($half)
            ->create(['base_ip' => '2001:db8::', 'gateway' => null, 'prefix_length_from' => 32, 'prefix_length_to' => 64]);
        Address::factory()->for($onDemand, 'addressBlock')
            ->create(['ip' => '2001:db8:0:1::', 'prefix_length' => 64, 'state' => AddressState::Assigned]);

        Address::factory()->for($block($full, '10.0.2.0', 31), 'addressBlock')->count(2)
            ->create(['state' => AddressState::Assigned]);

        AddressBlock::factory()->ipv6()->for($sparse)
            ->create(['base_ip' => '2001:db9::', 'gateway' => null, 'prefix_length_from' => 32, 'prefix_length_to' => 64]);
        $sparse->networkInterfaces()->attach(NetworkInterface::factory()->create());
        // Nothing generated: not 0% in use.
        $block($empty, '10.0.3.0', 30);

        expect(sorted('/api/admin/address-block-groups', $sort, 'name'))->toBe($expected);
    })->with([
        'name' => ['name', ['empty', 'full', 'Half', 'sparse']],
        'name, descending' => ['-name', ['sparse', 'Half', 'full', 'empty']],
        'blocks' => ['address_blocks_count', ['full', 'sparse', 'empty', 'Half']],
        'nodes, descending' => ['-nodes_count', ['sparse', 'empty', 'full', 'Half']],
        'in use' => ['in_use', ['Half', 'full', 'sparse', 'empty']],
        'in use, descending' => ['-in_use', ['full', 'Half', 'empty', 'sparse']],
    ]);

    it('sorts a group\'s nodes', function (string $sort, array $expected): void {
        $group = AddressBlockGroup::factory()->create();
        foreach ([['bravo', 'a.test', 'vmbr2'], ['Alpha', 'b.test', 'vmbr1']] as [$name, $fqdn, $bridge]) {
            $node = Node::factory()->create(['display_name' => $name, 'fqdn' => $fqdn]);
            $group->networkInterfaces()->attach(NetworkInterface::factory()->for($node)->create(['name' => $bridge]));
        }

        expect(sorted("/api/admin/address-block-groups/{$group->id}/nodes", $sort, 'node.display_name'))->toBe($expected);
    })->with([
        'node' => ['node', ['Alpha', 'bravo']],
        'node, descending' => ['-node', ['bravo', 'Alpha']],
        'FQDN' => ['fqdn', ['bravo', 'Alpha']],
        'interface' => ['name', ['Alpha', 'bravo']],
    ]);

    it('sorts a block\'s addresses', function (string $sort, array $expected): void {
        [, , $server] = createServerModel();
        $block = AddressBlock::factory()->create(['base_ip' => '10.0.0.0', 'prefix_length_from' => 28]);
        $address = Address::factory()->for($block, 'addressBlock');
        $address->create(['ip' => '10.0.0.10']);
        $address->create(['ip' => '10.0.0.9', 'state' => AddressState::Assigned, 'server_id' => $server->id]);
        $address->systemReserved()->create(['ip' => '10.0.0.1']);
        $address->create(['ip' => '10.0.0.3', 'state' => AddressState::Reserved]);

        $url = "/api/admin/address-block-groups/{$block->address_block_group_id}/address-blocks/{$block->id}/addresses";

        expect(array_map(fn (string $ip) => (int) Str::afterLast($ip, '.'), sorted($url, $sort, 'ip')))->toBe($expected);
    })->with([
        'address' => ['ip', [1, 3, 9, 10]],
        'address, descending' => ['-ip', [10, 9, 3, 1]],
        'state' => ['state', [9, 3, 1, 10]],
        'server' => ['server', [9, 10, 1, 3]],
    ]);
});

it('sorts API tokens', function (string $sort, array $expected): void {
    $zoe = User::factory()->create(['name' => 'Zoe']);
    $adam = User::factory()->create(['name' => 'Adam']);

    foreach ([
        ['bravo', $zoe, now()->subDay(), null],
        ['Alpha', $adam, null, now()->addYear()],
        ['charlie', null, now()->subHour(), now()->addDay()],
    ] as [$name, $creator, $usedAt, $expiresAt]) {
        (new PersonalAccessToken)->forceFill([
            'tokenable_type' => $zoe->getMorphClass(), 'tokenable_id' => $zoe->id,
            'name' => $name, 'token' => hash('sha256', $name), 'abilities' => ['*'],
            'type' => ApiKeyType::APPLICATION, 'created_by' => $creator?->id,
            'last_used_at' => $usedAt, 'expires_at' => $expiresAt,
        ])->save();
    }

    expect(sorted('/api/admin/tokens', $sort, 'name'))->toBe($expected);
})->with([
    'name' => ['name', ['Alpha', 'bravo', 'charlie']],
    'creator' => ['created_by', ['Alpha', 'bravo', 'charlie']],
    'creator, descending' => ['-created_by', ['bravo', 'Alpha', 'charlie']],
    'last used, latest first' => ['-last_used_at', ['charlie', 'bravo', 'Alpha']],
    'expiry, soonest first' => ['expires_at', ['charlie', 'Alpha', 'bravo']],
]);

describe('webhooks', function (): void {
    beforeEach(function (): void {
        $webhook = fn (string $url, ?string $description, bool $enabled) => Webhook::create([
            'url' => $url, 'description' => $description, 'is_enabled' => $enabled,
            'events' => ['*'], 'secret' => Webhook::generateSecret(),
        ]);
        $delivery = fn (Webhook $webhook, int $minutesAgo, int $attempts, ?int $status) => (new WebhookDelivery)->forceFill([
            'uuid' => (string) Str::uuid(), 'webhook_id' => $webhook->id, 'event' => 'ping', 'payload' => [],
            'status' => WebhookDeliveryStatus::SUCCEEDED, 'attempts' => $attempts, 'response_status' => $status,
            'created_at' => now()->subMinutes($minutesAgo),
        ])->save();

        $this->bravo = $webhook('https://bravo.test', 'Alerts', false);
        $alpha = $webhook('https://alpha.test', null, true);
        $webhook('https://charlie.test', 'Billing', true);
        $delivery($this->bravo, 1, 3, 500);
        $delivery($this->bravo, 30, 1, 200);
        $delivery($this->bravo, 10, 2, null);
        $delivery($alpha, 5, 1, 200);
    });

    it('sorts webhooks', function (string $sort, array $expected): void {
        expect(array_map(
            fn (string $url) => Str::between($url, '//', '.'),
            sorted('/api/admin/webhooks', $sort, 'url'),
        ))->toBe($expected);
    })->with([
        'no sort, oldest first' => ['', ['bravo', 'alpha', 'charlie']],
        'URL' => ['url', ['alpha', 'bravo', 'charlie']],
        'description, descending' => ['-description', ['charlie', 'bravo', 'alpha']],
        'state, enabled first' => ['is_enabled', ['alpha', 'charlie', 'bravo']],
        'latest delivery, newest first' => ['-latest_delivery', ['bravo', 'alpha', 'charlie']],
    ]);

    it('sorts a webhook\'s deliveries', function (string $sort, array $expected): void {
        expect(sorted("/api/admin/webhooks/{$this->bravo->uuid}/deliveries", $sort, 'attempts'))->toBe($expected);
    })->with([
        'time' => ['created_at', [1, 2, 3]],
        'attempts, descending' => ['-attempts', [3, 2, 1]],
        'response' => ['response_status', [1, 3, 2]],
    ]);
});

// An ISO whose size nobody gave is stored as 0 and shown as unknown.
it('sorts ISOs', function (string $sort, array $expected): void {
    ISO::factory()->create(['name' => 'bravo', 'file_name' => 'a.iso', 'size' => 300]);
    ISO::factory()->create(['name' => 'Alpha', 'file_name' => 'c.iso', 'size' => 0]);
    ISO::factory()->create(['name' => 'charlie', 'file_name' => 'b.iso', 'size' => 100]);

    expect(sorted('/api/admin/isos', $sort, 'name'))->toBe($expected);
})->with([
    'name' => ['name', ['Alpha', 'bravo', 'charlie']],
    'file' => ['file_name', ['bravo', 'charlie', 'Alpha']],
    'size' => ['size', ['charlie', 'bravo', 'Alpha']],
    'size, descending' => ['-size', ['bravo', 'charlie', 'Alpha']],
]);

it('sorts a server\'s backups', function (string $sort, array $expected): void {
    [$owner, , $server] = createServerModel();
    foreach ([['bravo', 300, now(), 1], ['Alpha', 100, now(), 3], ['charlie', 200, null, 2]] as [$name, $size, $completedAt, $daysAgo]) {
        Backup::factory()->for($server)->create(['name' => $name, 'size' => $size, 'completed_at' => $completedAt])
            ->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();
    }

    expect(sorted("/api/client/v1/servers/{$server->uuid}/backups", $sort, 'name', $owner))->toBe($expected);
})->with([
    'name' => ['name', ['Alpha', 'bravo', 'charlie']],
    'size, unfinished last' => ['size', ['Alpha', 'bravo', 'charlie']],
    'size, descending' => ['-size', ['bravo', 'Alpha', 'charlie']],
    'created' => ['created_at', ['Alpha', 'charlie', 'bravo']],
    'created, by its older name' => ['-created_at', ['bravo', 'charlie', 'Alpha']],
]);
