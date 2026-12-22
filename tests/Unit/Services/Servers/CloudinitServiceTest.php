<?php

use App\Data\Server\Eloquent\PrimaryAddressesData;
use App\Data\Server\Proxmox\Config\CloudinitConfigData;
use App\Data\Server\Proxmox\Config\IpConfigData;
use App\Exceptions\Http\Server\ConfigModifiedException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Services\Servers\CloudinitService;
use Illuminate\Support\Facades\Http;

/** An in-memory IPv4 Address (gateway resolves off its block; no DB needed). */
function fakeIpv4(string $ip, int $prefixLength, string $gateway): Address
{
    $block = new AddressBlock;
    $block->gateway = $gateway;

    $address = new Address;
    $address->ip = $ip;
    $address->prefix_length = $prefixLength;
    $address->setRelation('addressBlock', $block);

    return $address;
}

it('parses a PVE ipconfig string into structured fields, order-insensitively', function () {
    $parsed = IpConfigData::fromString('gw=127.0.0.1,ip=1.1.1.2/24');

    expect($parsed->ip)->toBe('1.1.1.2/24')
        ->and($parsed->gateway)->toBe('127.0.0.1')
        ->and($parsed->ip6)->toBeNull()
        ->and($parsed->gateway6)->toBeNull()
        // key order doesn't change the parsed structure — the basis for no-op detection
        ->and($parsed->toArray())->toBe(IpConfigData::fromString('ip=1.1.1.2/24,gw=127.0.0.1')->toArray());
});

it('models per-NIC ipconfig off the raw config, keyed by NIC index', function () {
    $cloudinit = CloudinitConfigData::fromRaw(serverConfigFixture()['data']);

    expect($cloudinit->ipConfigs->get(0)?->ip)->toBe('1.1.1.2/24')
        ->and($cloudinit->ipConfigs->get(0)?->gateway)->toBe('127.0.0.1');
});

it('skips the hostname write when name and searchdomain already match', function () {
    // The fixture is named "windows.com".
    Http::fake([
        '*/qemu/*/config' => Http::response(serverConfigFixture(['searchdomain' => 'com']), 200),
        '*' => Http::response(['data' => 'ok'], 200),
    ]);

    [, , $server] = createServerModel();

    app(CloudinitService::class)->setHostname($server, 'windows.com');

    Http::assertNotSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), '/config'));
});

it('writes name and searchdomain when the hostname changed', function () {
    Http::fake([
        '*/qemu/*/config' => Http::response(serverConfigFixture(), 200),
        '*' => Http::response(['data' => 'ok'], 200),
    ]);

    [, , $server] = createServerModel();

    app(CloudinitService::class)->setHostname($server, 'web1.example.com');

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), '/config')
        && ($request['name'] ?? null) === 'web1.example.com'
        && ($request['searchdomain'] ?? null) === 'example.com');
});

it('skips ipconfig writes for NICs already at the desired address', function () {
    // Fixture ipconfig0 is exactly "ip=1.1.1.2/24,gw=127.0.0.1".
    Http::fake([
        '*/qemu/*/config' => Http::response(serverConfigFixture(), 200),
        '*' => Http::response(['data' => 'ok'], 200),
    ]);

    [, , $server] = createServerModel();

    app(CloudinitService::class)->setIpConfig($server, fakeIpv4('1.1.1.2', 24, '127.0.0.1'), null);

    Http::assertNotSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), '/config'));
});

it('writes ipconfig for a NIC whose address changed', function () {
    Http::fake([
        '*/qemu/*/config' => Http::response(serverConfigFixture(), 200),
        '*' => Http::response(['data' => 'ok'], 200),
    ]);

    [, , $server] = createServerModel();

    app(CloudinitService::class)->setIpConfig($server, fakeIpv4('9.9.9.9', 24, '127.0.0.1'), null);

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), '/config')
        && ($request['ipconfig0'] ?? null) === 'ip=9.9.9.9/24,gw=127.0.0.1');
});

it('clears the search domain that repeated a single-label hostname', function (string $current, ?string $deleted) {
    fakeProxmox(['*/config' => Http::response(serverConfigFixture(['name' => 'web1', 'searchdomain' => $current]))]);
    [, , $server] = createServerModel();

    app(CloudinitService::class)->setHostname($server, 'web2');

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && $request['name'] === 'web2'
        && ($request->data()['delete'] ?? null) === $deleted
        && ! isset($request['searchdomain']));
})->with([
    'the old hostname, which made web1.web1' => ['web1', 'searchdomain'],
    'one an admin set in Proxmox' => ['example.com', null],
]);

it('reads the nameservers back, however many there are', function (string $stored, array $expected) {
    fakeProxmox(['*/config' => Http::response(serverConfigFixture(['nameserver' => $stored]))]);
    [, , $server] = createServerModel();

    expect(app(CloudinitService::class)->getNameservers($server))->toBe($expected);
})->with([
    'none' => ['', []],
    'one' => ['1.1.1.1', ['1.1.1.1']],
    'IPv4 and IPv6' => ['1.1.1.1 2606:4700:4700::1111', ['1.1.1.1', '2606:4700:4700::1111']],
]);

it('reads the config again and retries when it changed under a write', function () {
    $reads = 0;
    fakeProxmox(['*/config' => function ($request) use (&$reads) {
        if ($request->method() === 'GET') {
            $reads++;

            return Http::response(serverConfigFixture(['digest' => "digest-{$reads}"]));
        }

        return $request['digest'] === 'digest-1'
            ? Http::response(['data' => null, 'message' => "checksum mismatch (file change by other user?)\n"], 500)
            : Http::response(['data' => null]);
    }]);
    [, , $server] = createServerModel();

    app(CloudinitService::class)->setIpConfig($server, fakeIpv4('9.9.9.9', 24, '127.0.0.1'), null);

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && $request['digest'] === 'digest-2'
        && $request['ipconfig0'] === 'ip=9.9.9.9/24,gw=127.0.0.1');
});

it('threads the config digest through setIpConfig and surfaces a mismatch as a 409', function () {
    Http::fake([
        // getConfig() carries the digest we echo back on the write, and Proxmox rejects every
        // write because the config keeps changing.
        '*/qemu/*/config' => fn ($request) => $request->method() === 'GET'
            ? Http::response(serverConfigFixture(), 200)
            : Http::response(
                ['data' => null, 'errors' => ['detected modified configuration - file changed by other user? Try again.']],
                500,
            ),
        '*' => Http::response(['data' => 'ok'], 200),
    ]);

    [, , $server] = createServerModel();

    expect(fn () => app(CloudinitService::class)->setIpConfig($server, null, null))
        ->toThrow(ConfigModifiedException::class);
});

it('takes the default nameservers from the pool of the primary address, then the node', function () {
    [, $node, $server] = createServerModel();
    $pool = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->create(['address_block_group_id' => $pool->id]);
    $address = Address::factory()->create(['address_block_id' => $block->id]);
    $primary = new PrimaryAddressesData(ipv4: $address, ipv6: null);
    $service = app(CloudinitService::class);

    expect($service->defaultNameservers($server, $primary))->toBe([]);

    $node->update(['nameservers' => ['9.9.9.9']]);
    expect($service->defaultNameservers($server->refresh(), $primary))->toBe(['9.9.9.9']);

    $pool->update(['nameservers' => ['1.1.1.1', '1.0.0.1']]);
    expect($service->defaultNameservers($server, new PrimaryAddressesData(ipv4: $address->fresh(), ipv6: null)))
        ->toBe(['1.1.1.1', '1.0.0.1']);
});
