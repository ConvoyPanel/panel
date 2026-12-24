<?php

use App\Enums\Node\NodeStatus;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\GuestIdentityService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const OWN_UUID = '11111111-0000-4000-8000-000000000001';
const FOREIGN_UUID = 'ffffffff-0000-4000-8000-000000000009';

/** The config Proxmox has at every VMID, or null for no VM there. */
function fakeGuestConfig(?array $config): void
{
    Http::fake([
        '*/config' => $config === null
            ? Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist\n"], 500)
            : Http::response(['data' => $config]),
    ]);
}

function giveAddress(Server $server): void
{
    Address::factory()->create([
        'address_block_id' => AddressBlock::factory()->create()->id,
        'ip' => '192.0.2.10',
        'server_id' => $server->id,
    ]);
}

function identities(): GuestIdentityService
{
    return app(GuestIdentityService::class);
}

beforeEach(function () {
    $this->server = Server::factory()->create(['hostname' => 'web1.example.com', 'smbios_uuid' => OWN_UUID]);
});

it('tells whose guest has the VMID', function (?string $recorded, ?array $config, VmidOwner $owner) {
    $this->server->forceFill(['smbios_uuid' => $recorded])->save();
    fakeGuestConfig($config);

    expect(identities()->identify($this->server))->toBe($owner);

    // Asking changes nothing.
    expect($this->server->fresh())->smbios_uuid->toBe($recorded)->flagged_at->toBeNull();
})->with([
    'its UUID, in any case and place' => [OWN_UUID, ['name' => 'renamed', 'smbios1' => 'manufacturer=x,uuid='.strtoupper(OWN_UUID)], VmidOwner::THIS_SERVER],
    'another UUID and nothing in common' => [OWN_UUID, ['name' => 'db', 'smbios1' => 'uuid='.FOREIGN_UUID], VmidOwner::ANOTHER_GUEST],
    'another UUID, and its name, which a customer can choose' => [OWN_UUID, ['name' => 'web1.example.com', 'smbios1' => 'uuid='.FOREIGN_UUID], VmidOwner::ANOTHER_GUEST],
    'no VM there' => [OWN_UUID, null, VmidOwner::NO_GUEST],
    'one still being created' => [OWN_UUID, ['lock' => 'create'], VmidOwner::UNKNOWN],
    'no UUID recorded, and only its name' => [null, ['name' => 'web1.example.com', 'smbios1' => 'uuid='.FOREIGN_UUID], VmidOwner::UNKNOWN],
    'no UUID recorded, and nothing in common' => [null, ['name' => 'db', 'smbios1' => 'uuid='.FOREIGN_UUID], VmidOwner::UNKNOWN],
]);

it('recognizes a guest without a recorded UUID by an address', function (string $ipconfig, VmidOwner $owner) {
    $this->server->forceFill(['smbios_uuid' => null])->save();
    giveAddress($this->server);
    fakeGuestConfig(['name' => 'renamed', 'ipconfig0' => $ipconfig, 'smbios1' => 'uuid='.FOREIGN_UUID]);

    expect(identities()->identify($this->server))->toBe($owner);
})->with([
    'its own' => ['ip=192.0.2.10/24,gw=192.0.2.1', VmidOwner::THIS_SERVER],
    'one that starts the same' => ['ip=192.0.2.100/24,gw=192.0.2.10', VmidOwner::UNKNOWN],
    'none' => ['ip=dhcp', VmidOwner::UNKNOWN],
]);

it('looks at another node and VMID when asked to', function () {
    $target = Node::factory()->create(['name' => 'target']);
    fakeGuestConfig(['name' => 'db', 'smbios1' => 'uuid='.FOREIGN_UUID]);

    expect(fn () => identities()->assertOwn($this->server, $target, 4321))
        ->toThrow(GuestIdentityException::class, 'VMID 4321');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/nodes/target/qemu/4321/config'));
    expect($this->server->vmid)->not->toBe(4321)
        ->and($this->server->fresh())->flagged_at->toBeNull();
});

it('records the UUID a recognized guest has, and leaves the guest alone', function () {
    $this->server->forceFill(['smbios_uuid' => null])->save();
    giveAddress($this->server);
    fakeGuestConfig(['name' => 'renamed', 'ipconfig0' => 'ip=192.0.2.10/24', 'smbios1' => 'uuid='.strtoupper(FOREIGN_UUID)]);

    expect(identities()->remember($this->server))->toBeTrue()
        ->and($this->server->fresh()->smbios_uuid)->toBe(FOREIGN_UUID);

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

it('flags a server whose guest has another UUID, and unflags it once that is over', function () {
    fakeGuestConfig(['name' => 'db', 'smbios1' => 'uuid='.FOREIGN_UUID]);

    expect(fn () => identities()->assertNotReplaced($this->server))->toThrow(GuestIdentityException::class);
    expect($this->server->fresh())
        ->flag_reason->toBe(ServerFlagReason::IDENTITY_MISMATCH)
        ->flag_properties->toBe(['vmid' => $this->server->vmid, 'node' => $this->server->node->name]);

    Http::swap(new Factory);
    fakeGuestConfig(['smbios1' => 'uuid='.OWN_UUID]);

    identities()->assertNotReplaced($this->server);
    expect($this->server->fresh())->flagged_at->toBeNull();
});

it('keeps a flag that is about something else, and still refuses', function () {
    $this->server->raiseFlag(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED, ['node' => 'old', 'node_id' => 1, 'vmid' => 5]);
    fakeGuestConfig(['name' => 'db', 'smbios1' => 'uuid='.FOREIGN_UUID]);

    expect(fn () => identities()->assertNotReplaced($this->server))->toThrow(GuestIdentityException::class);
    expect($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
});

it('flags a server it cannot recognize the guest of, whatever its name is', function (string $check) {
    $this->server->forceFill(['smbios_uuid' => null])->save();
    // A customer can rename their server to the name of somebody else's VM.
    fakeGuestConfig(['name' => 'web1.example.com', 'smbios1' => 'uuid='.FOREIGN_UUID]);

    expect(fn () => identities()->{$check}($this->server))->toThrow(GuestIdentityException::class);

    expect($this->server->fresh())->flag_reason->toBe(ServerFlagReason::IDENTITY_MISMATCH)->smbios_uuid->toBeNull();

    // An administrator says so, on the flag.
    identities()->accept($this->server);
    identities()->{$check}($this->server);

    expect($this->server->fresh())->smbios_uuid->toBe(FOREIGN_UUID)->flagged_at->toBeNull();
})->with(['assertNotReplaced', 'assertOwn']);

it('flags them in the hourly run that records UUIDs, and adopts none', function () {
    $this->server->forceFill(['smbios_uuid' => null])->save();
    $this->server->node->forceFill(['status' => NodeStatus::ONLINE, 'status_checked_at' => now()])->save();
    fakeGuestConfig(['name' => 'web1.example.com', 'smbios1' => 'uuid='.FOREIGN_UUID]);

    $this->artisan('servers:record-identities')->assertSuccessful();

    expect($this->server->fresh())->flag_reason->toBe(ServerFlagReason::IDENTITY_MISMATCH)->smbios_uuid->toBeNull();
});

it('waits for a guest that is still being created', function () {
    fakeGuestConfig(['lock' => 'create']);

    identities()->assertNotReplaced($this->server);

    expect($this->server->fresh())->flagged_at->toBeNull();
});

it('takes the UUID a backup brought back for the server\'s, until its settings are written', function (array $state) {
    // The restore made sure that the backup is of the server's VM, and kept its UUID.
    $this->server->forceFill([...$state, 'former_smbios_uuids' => [FOREIGN_UUID]])->save();
    fakeGuestConfig(['name' => 'old', 'smbios1' => 'uuid='.FOREIGN_UUID]);

    identities()->assertOwn($this->server);

    expect($this->server->fresh()->smbios_uuid)->toBe(OWN_UUID);

    // Any other VM isn't the server's then either.
    $this->server->forceFill(['former_smbios_uuids' => null])->save();
    expect(fn () => identities()->assertOwn($this->server))->toThrow(GuestIdentityException::class);
})->with([
    'while restoring' => [['lifecycle' => ServerLifecycle::RESTORING_BACKUP]],
    'after a restore without them' => [['flagged_at' => now(), 'flag_reason' => ServerFlagReason::RESTORE_INCOMPLETE]],
]);

it('takes the guest for the server\'s once an admin says it is', function () {
    $this->server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, ['vmid' => 1, 'node' => 'pve']);
    fakeGuestConfig(['name' => 'db', 'smbios1' => 'uuid='.FOREIGN_UUID]);

    identities()->accept($this->server);

    expect($this->server->fresh())->smbios_uuid->toBe(FOREIGN_UUID)->flagged_at->toBeNull();
});

it('does not take another server\'s guest', function () {
    Server::factory()->create(['smbios_uuid' => FOREIGN_UUID, 'node_id' => $this->server->node_id, 'vmid' => $this->server->vmid]);
    fakeGuestConfig(['smbios1' => 'uuid='.FOREIGN_UUID]);

    expect(fn () => identities()->accept($this->server))->toThrow(GuestIdentityException::class);
    expect($this->server->fresh()->smbios_uuid)->toBe(OWN_UUID);
});

it('gives a copy that has the first server\'s UUID its own once an admin says it is the server\'s', function (?string $recorded) {
    // An imported copy whose new UUID was lost when it was moved, or never written.
    Server::factory()->create(['smbios_uuid' => FOREIGN_UUID]);
    $this->server->forceFill(['smbios_uuid' => $recorded])->save();
    $this->server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, ['vmid' => $this->server->vmid, 'node' => $this->server->node->name]);
    fakeGuestConfig(['name' => 'copy', 'smbios1' => 'uuid='.FOREIGN_UUID.',serial=abc']);

    identities()->accept($this->server);

    $server = $this->server->fresh();
    expect($server)->flagged_at->toBeNull()
        ->smbios_uuid->not->toBe(FOREIGN_UUID)
        ->hasHadGuest(FOREIGN_UUID)->toBeTrue()
        ->and($recorded ?? $server->smbios_uuid)->toBe($server->smbios_uuid);
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['smbios1'] === "uuid={$server->smbios_uuid},serial=abc");
})->with(['with one recorded' => OWN_UUID, 'without' => null]);

it('passes on that the node did not answer', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);

    expect(fn () => identities()->assertOwn($this->server))->toThrow(ConnectionException::class);
    expect($this->server->fresh())->flagged_at->toBeNull();
});
