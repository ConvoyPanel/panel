<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\DeleteVmJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Nodes\GuestStateCache;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\ServerSuspensionService;
use App\Services\Servers\VmSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/*
 * The VM with a server's VMID was replaced in Proxmox by another one. Nothing the panel sends for
 * the server may reach it.
 */

const REPLACED_BY = 'ffffffff-0000-4000-8000-000000000009';
const RECORDED_UUID = 'aaaaaaaa-0000-4000-8000-000000000001';

/** Every request that would have changed something on the node. */
function writesToProxmox(): array
{
    return Http::recorded(fn (Request $request) => $request->method() !== 'GET')
        ->map(fn (array $pair) => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))
        ->values()
        ->all();
}

beforeEach(function (): void {
    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->refresh();
    $this->admin = User::factory()->create(['is_root_admin' => true]);
});

/** The guest at the server's VMID has another UUID, and nothing else of the server's. */
function replaceGuest(array $overrides = []): void
{
    fakeProxmox($overrides + [
        '*/config' => Http::response(serverConfigFixture(['name' => 'db', 'ipconfig0' => 'ip=dhcp', 'smbios1' => 'uuid='.REPLACED_BY])),
    ]);
}

it('refuses to act on another guest and flags the server', function (Closure $act): void {
    replaceGuest([
        '*/status/current' => Http::response(['data' => ['status' => 'stopped', 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0]]),
        // A backup that could be restored, since that is looked at first.
        '*/vzdump/extractconfig*' => Http::response(['data' => "boot: order=scsi0\nscsi0: local-lvm:vm-100-disk-0,size=1G\n"]),
    ]);

    $act->call($this)->assertConflict()->assertJsonPath('code', 'guest_not_recognized');

    expect(writesToProxmox())->toBe([])
        ->and($this->server->fresh())
        ->flag_reason->toBe(ServerFlagReason::IDENTITY_MISMATCH)
        ->lifecycle->toBe(ServerLifecycle::READY)
        ->and($this->server->deployments()->count())->toBe(0);
})->with([
    'power' => [fn () => $this->actingAs($this->user)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/power", ['command' => 'kill'])],
    'console' => [fn () => $this->actingAs($this->user)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/create-console-session", ['type' => 'novnc'])],
    'rebuild' => [fn () => $this->actingAs($this->user)->withSession(confirmedSession())
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
        ])],
    'restore' => [function () {
        $backup = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->server->storage_id]);

        return $this->actingAs($this->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/backups/{$backup->uuid}/restore");
    }],
]);

it('says nothing about what the other guest does', function (ServerFlagReason $flag, string $code, string $field): void {
    replaceGuest([
        '*/status/current' => Http::response(['data' => ['status' => 'running', 'uptime' => 9000, 'cpu' => 0.7, 'maxmem' => 1024, 'mem' => 512]]),
    ]);
    app(GuestStateCache::class)->observe($this->server, PowerState::RUNNING);
    $this->server->raiseFlag($flag, ['vmid' => $this->server->vmid, 'node' => 'pve']);

    foreach ([
        [$this->user, "/api/client/v1/servers/{$this->server->uuid}"],
        [$this->admin, "/api/admin/servers/{$this->server->uuid}"],
    ] as [$user, $url]) {
        $this->actingAs($user)->getJson("{$url}/state")
            ->assertConflict()
            ->assertJsonPath('code', $code)
            ->assertJsonMissingPath('data');
    }

    Http::assertNothingSent();

    // The customer is told that something is wrong, and an administrator what.
    $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonPath("data.{$field}", true)
        ->assertJsonPath('data.power_state', null)
        ->assertJsonPath('data.flag_reason', null);
    $this->getJson('/api/client/v1/servers')
        ->assertJsonPath("data.0.{$field}", true)
        ->assertJsonPath('data.0.power_state', null);

    $this->server->clearFlag();

    $this->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertJsonPath("data.{$field}", false)
        ->assertJsonPath('data.power_state', 'running');
    $this->getJson("/api/client/v1/servers/{$this->server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.power_state', 'running');
})->with([
    'replaced' => [ServerFlagReason::IDENTITY_MISMATCH, 'guest_not_recognized', 'is_guest_unrecognized'],
    // The poll found no VM, and somebody has made one with its VMID since.
    'missing until just now' => [ServerFlagReason::GUEST_MISSING, 'guest_missing', 'is_guest_missing'],
]);

it('leaves the flag of a missing VM to the poll, whatever has its VMID since', function (string $uuid): void {
    fakeProxmox(['*/config' => Http::response(serverConfigFixture(['name' => 'db', 'smbios1' => "uuid={$uuid}"]))]);
    $this->server->forceFill(['smbios_uuid' => RECORDED_UUID])->save();
    $this->server->raiseFlag(ServerFlagReason::GUEST_MISSING, ['vmid' => $this->server->vmid, 'node' => 'pve']);

    app(GuestIdentityService::class)->check($this->server);
    $this->actingAs($this->user)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/power", ['command' => 'start'])
        ->assertConflict()->assertJsonPath('code', 'guest_missing');
    $this->getJson("/api/client/v1/servers/{$this->server->uuid}/state")
        ->assertConflict()->assertJsonPath('code', 'guest_missing');

    expect($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::GUEST_MISSING)
        ->and(writesToProxmox())->toBe([]);
})->with(['another one' => REPLACED_BY, 'its own' => RECORDED_UUID]);

it('suspends the server without stopping the other guest, and leaves it off after', function (): void {
    replaceGuest();

    app(ServerSuspensionService::class)->toggle($this->server);

    expect($this->server->fresh())->suspended_at->not->toBeNull()->is_started_on_unsuspend->toBeFalse()
        ->and(writesToProxmox())->toBe([]);
});

it('writes no settings to another guest', function (): void {
    replaceGuest();

    expect(fn () => app(VmSyncService::class)->handle($this->server))->toThrow('VMID');
    expect(writesToProxmox())->toBe([]);
});

it('records the UUID of a guest from before it was kept, instead of giving the guest a new one', function (): void {
    $this->server->forceFill(['smbios_uuid' => null])->save();
    Address::factory()->create(['address_block_id' => AddressBlock::factory()->create()->id, 'ip' => '192.0.2.10', 'server_id' => $this->server->id]);
    fakeProxmox([
        '*/config' => Http::response(serverConfigFixture(['ipconfig0' => 'ip=192.0.2.10/24', 'smbios1' => 'uuid='.REPLACED_BY])),
        '*/firewall/ipset' => Http::response(['data' => []]),
    ]);

    app(VmSyncService::class)->handle($this->server);

    expect($this->server->fresh()->smbios_uuid)->toBe(REPLACED_BY);
    Http::assertNotSent(fn (Request $request) => isset($request['smbios1']));
});

it('records the UUIDs of servers that have none every hour', function (): void {
    $this->node->update(['status' => 'online']);
    $this->server->forceFill(['smbios_uuid' => null])->save();
    $installing = Server::factory()->create(['node_id' => $this->node->id, 'lifecycle' => ServerLifecycle::INSTALLING]);
    Address::factory()->create(['address_block_id' => AddressBlock::factory()->create()->id, 'ip' => '192.0.2.10', 'server_id' => $this->server->id]);
    fakeProxmox(['*/config' => Http::response(serverConfigFixture(['ipconfig0' => 'ip=192.0.2.10/24']))]);

    $this->artisan('servers:record-identities')->assertSuccessful();

    expect($this->server->fresh()->smbios_uuid)->toBe(FIXTURE_GUEST_UUID)
        ->and($installing->fresh()->smbios_uuid)->toBeNull();
});

describe('confirming the VM', function (): void {
    beforeEach(function (): void {
        $this->server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, ['vmid' => $this->server->vmid, 'node' => $this->node->name]);
        $this->confirm = fn () => $this->actingAs($this->admin)
            ->postJson("/api/admin/servers/{$this->server->uuid}/confirm-guest");
    });

    it('takes it as the server\'s from then on, also after a failed deletion', function (): void {
        $this->server->update(['lifecycle' => ServerLifecycle::DELETION_FAILED]);
        replaceGuest();

        ($this->confirm)()->assertNoContent();

        expect($this->server->fresh())->smbios_uuid->toBe(REPLACED_BY)->flagged_at->toBeNull()
            ->and(writesToProxmox())->toBe([])
            ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_GUEST_CONFIRMED)->first()->properties)
            ->toMatchArray(['vmid' => $this->server->vmid, 'smbios_uuid' => REPLACED_BY]);

        ($this->confirm)()->assertConflict();
    });

    it('takes the one Proxmox moved to another node of the cluster', function (): void {
        $cluster = Cluster::factory()->create();
        $this->node->update(['cluster_id' => $cluster->id]);
        $other = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'elsewhere']);
        $this->server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, ['vmid' => $this->server->vmid, 'node' => $other->name]);
        replaceGuest([
            "*/nodes/{$this->node->name}/qemu/*/config" => Http::response(['message' => 'does not exist'], 500),
        ]);

        ($this->confirm)()->assertNoContent();

        expect($this->server->fresh()->smbios_uuid)->toBe(REPLACED_BY);
    });

    it('gives a guest that has no UUID the server\'s', function (): void {
        replaceGuest(['*/config' => fn (Request $request) => Http::response($request->method() === 'GET'
            ? ['data' => ['name' => 'db']]
            : ['data' => null])]);

        ($this->confirm)()->assertNoContent();

        Http::assertSent(fn (Request $request) => ($request['smbios1'] ?? null) === 'uuid='.FIXTURE_GUEST_UUID);
        expect($this->server->fresh()->flagged_at)->toBeNull();
    });
});

it('refuses a start, a restart and a rebuild without quorum, before it stops anything', function (): void {
    $this->node->cluster()->associate(Cluster::factory()->create())->save();
    fakeProxmox(['*/cluster/status' => Http::response(['data' => [['type' => 'cluster', 'name' => 'prod', 'quorate' => 0]]])]);
    Bus::fake([DeleteVmJob::class]);

    $power = fn (string $command) => $this->actingAs($this->user)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/power", ['command' => $command]);

    $power('start')->assertConflict()->assertJsonPath('code', 'node_without_quorum');
    $power('restart')->assertConflict()->assertJsonPath('code', 'node_without_quorum');
    $this->actingAs($this->user)->withSession(confirmedSession())
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
        ])
        ->assertConflict()->assertJsonPath('code', 'node_without_quorum');

    expect(writesToProxmox())->toBe([]);

    $power('shutdown')->assertNoContent();
});
