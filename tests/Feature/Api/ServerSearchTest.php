<?php

use App\Enums\Admin\AdminPermission;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\Server;

/*
 * An abuse report names an address, a ticket comes from an email address and a node's log says
 * "VM 109". Each of them finds the server in the one search box, and the row says why it's there.
 */

beforeEach(function (): void {
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->owner->update(['name' => 'Wanda Maximoff', 'email' => 'wanda@customer.test']);
    $this->server->update(['name' => 'web-1', 'hostname' => 'shop.example.com', 'vmid' => 4109]);

    $v4 = AddressBlock::factory()->create(['base_ip' => '203.0.113.0', 'gateway' => '203.0.113.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $v6 = AddressBlock::factory()->create(['base_ip' => '2001:db8::', 'gateway' => '2001:db8::1', 'prefix_length_from' => 48, 'prefix_length_to' => 64]);
    Address::factory()->for($v4, 'addressBlock')->create(['ip' => '203.0.113.50', 'server_id' => $this->server->id, 'state' => 'assigned']);
    Address::factory()->for($v6, 'addressBlock')->create(['ip' => '2001:db8:0:7::', 'server_id' => $this->server->id, 'state' => 'assigned']);

    // One more of each, which none of the searches below are for.
    $this->other = Server::factory()->create(['name' => 'mail-1', 'hostname' => 'mail.example.org', 'vmid' => 41090, 'node_id' => $this->node->id]);
    Address::factory()->for($v4, 'addressBlock')->create(['ip' => '203.0.113.5', 'server_id' => $this->other->id, 'state' => 'assigned']);
});

function searchServers(string $area, string $term): array
{
    return test()->getJson("/api/{$area}/servers?".http_build_query(['filter' => ['*' => $term]]))
        ->assertOk()
        ->json('data');
}

it('finds a server for staff by what a report names it by', function (string $term, ?array $match): void {
    $this->actingAs(admin());

    $found = searchServers('admin', $term);

    expect(array_column($found, 'id'))->toBe([$this->server->id])
        ->and($found[0]['match'] ?? null)->toBe($match);
})->with([
    'name' => ['web', null],
    'hostname' => ['SHOP.example', ['field' => 'hostname', 'value' => 'shop.example.com']],
    'address' => ['203.0.113.50', ['field' => 'address', 'value' => '203.0.113.50']],
    'the start of an address' => ['2001:DB8:', ['field' => 'address', 'value' => '2001:db8:0:7::']],
    'an address in its subnet' => ['2001:db8:0:7::beef', ['field' => 'address', 'value' => '2001:db8:0:7::']],
    'a network' => ['203.0.113.48/28', ['field' => 'address', 'value' => '203.0.113.50']],
    'VMID' => ['4109', ['field' => 'vmid', 'value' => '4109']],
    'owner' => ['wanda', ['field' => 'owner', 'value' => 'Wanda Maximoff']],
    'email' => ['wanda@customer', ['field' => 'owner', 'value' => 'wanda@customer.test']],
]);

it('explains a search, not the other filters', function (): void {
    $this->actingAs(admin());

    $filter = ['node_id' => $this->node->id, 'user_id' => $this->owner->id];
    $list = fn (array $filter) => $this->getJson('/api/admin/servers?'.http_build_query(['filter' => $filter]))
        ->assertOk()
        ->json('data.0');

    expect($list($filter))->not->toHaveKey('match')
        ->and($list($filter + ['*' => 'wanda'])['match']['value'])->toBe('Wanda Maximoff');
});

it('finds a whole address, not the ones that start with it', function (): void {
    $this->actingAs(admin());

    expect(array_column(searchServers('admin', '203.0.113.5'), 'id'))->toBe([$this->other->id]);
});

it('takes anything for a search', function (string $term): void {
    $this->actingAs(admin());

    expect(searchServers('admin', $term))->toBe([]);
})->with(['999.1.1.1', '203.0.113.0/99', '::/129', '99999999999999999999', "o'neil%", ':', 'a.b:c']);

it('finds a customer\'s servers by name, hostname and address, and nothing about anybody else', function (): void {
    $this->actingAs($this->owner);

    foreach (['web', 'shop.example', '203.0.113.50'] as $term) {
        expect(array_column(searchServers('client/v1', $term), 'id'))->toBe([$this->server->id], $term);
    }

    foreach (['203.0.113.5', 'mail', '4109', 'wanda'] as $term) {
        expect(searchServers('client/v1', $term))->toBe([], $term);
    }
});

it('finds an address in any pool, with its block and its server', function (): void {
    $this->actingAs(operator([AdminPermission::ADDRESS_BLOCK_GROUPS_READ]));

    $find = fn (string $term) => $this->getJson('/api/admin/address-block-groups/addresses?filter[ip]='.urlencode($term))->assertOk();

    expect($find('203.0.113.5')->json('data.*.ip'))->toBe(['203.0.113.5'])
        ->and($find('203.0.113.')->json('data.*.ip'))->toBe(['203.0.113.5', '203.0.113.50'])
        ->and($find('203.0.113.50')->json('data.0.server.name'))->toBe('web-1')
        ->and($find('203.0.113.50')->json('data.0.address_block.address_block_group_id'))->toBeInt();
    $this->getJson('/api/admin/address-block-groups/addresses?filter[ip]=web')->assertJsonValidationErrorFor('filter.ip');

    $this->actingAs(operator([AdminPermission::SERVERS_READ]))
        ->getJson('/api/admin/address-block-groups/addresses')
        ->assertForbidden();
});
