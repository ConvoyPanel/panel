<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Backup\CheckBackupArchivesJob;
use App\Jobs\Server\MonitorBackupJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * Whose VM a backup is of. Proxmox backs up whatever has the server's VMID, and a restore gives its
 * disks to the server's owner, so the VM in the archive has to be known as the server's.
 */

const OTHER_GUEST = 'ffffffff-0000-4000-8000-000000000009';
const IDENTITY_ARCHIVE = 'vzdump-qemu-100-2026_12_24-03_00_05.vma.zst';

beforeEach(function (): void {
    Queue::fake();

    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->update(['vmid' => 100, 'hostname' => 'web-01']);
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->backup = Backup::factory()->for($this->server)->create([
        'storage_id' => $this->server->storage_id,
        'file_name' => IDENTITY_ARCHIVE,
        'is_locked' => false,
    ]);
    $this->restoreUrl = "/api/client/v1/servers/{$this->server->uuid}/backups/{$this->backup->uuid}/restore";
});

/** An archive of a VM with this in its config, or Proxmox's reason for not giving it. */
function fakeArchivedGuest(string $config, ?string $error = null, int $status = 500, array $overrides = []): void
{
    $disk = test()->server->storage->name.':vm-100-disk-0,size=1G';

    fakeProxmox($overrides + [
        '*/status/current' => Http::response(['data' => ['status' => 'stopped', 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0]]),
        '*/api2/json/nodes/*/qemu' => Http::response(['data' => 'UPID:node:restore']),
        '*/vzdump/extractconfig*' => $error === null
            ? Http::response(['data' => $config === '' ? '' : "boot: order=scsi0\nscsi0: {$disk}\n{$config}\n"])
            : Http::response(['data' => null, 'message' => $error], $status),
    ] + fakeRestorePreflight());
}

function assertNothingRestored(): void
{
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    Queue::assertNotPushed(MonitorBackupRestorationJob::class);

    expect(test()->server->fresh())->lifecycle->toBe(ServerLifecycle::READY)
        ->and(test()->server->deployments()->count())->toBe(0);
}

const OTHER_GUEST_CONFIG = 'name: db-prod
ipconfig0: ip=203.0.113.9/24,gw=203.0.113.1
smbios1: uuid='.OTHER_GUEST;

it('does not restore another VM\'s backup for a customer', function (array $body): void {
    fakeArchivedGuest(OTHER_GUEST_CONFIG);

    $response = $this->actingAs($this->user)->postJson($this->restoreUrl, $body)
        ->assertConflict()
        ->assertJsonPath('code', 'backup_not_recognized');

    // Whose it may be is for administrators.
    expect($response->json('message'))->not->toContain('db-prod')->not->toContain(OTHER_GUEST)
        ->and($response->json())->not->toHaveKey('details');
    assertNothingRestored();

    $this->getJson("/api/client/v1/servers/{$this->server->uuid}/backups")
        ->assertJsonPath('data.0.is_unrecognized', true);
})->with([
    'asked' => [[]],
    'claiming it is theirs' => [['confirm_guest' => true]],
]);

it('takes the VM\'s name and address for no proof', function (): void {
    // The customer chooses the name, and Convoy used to write both to whatever VM was there.
    $this->server->update(['hostname' => 'db-prod']);
    fakeArchivedGuest(OTHER_GUEST_CONFIG);

    $this->actingAs($this->user)->postJson($this->restoreUrl)->assertConflict();
    assertNothingRestored();
});

it('tells an administrator whose VM it is, and restores it once they confirm', function (): void {
    fakeArchivedGuest(OTHER_GUEST_CONFIG);

    $response = $this->actingAs($this->admin)->postJson($this->restoreUrl)
        ->assertConflict()
        ->assertJsonPath('code', 'backup_not_recognized')
        ->assertJsonPath('details', [
            'name' => 'db-prod',
            'addresses' => ['203.0.113.9'],
            'uuid' => OTHER_GUEST,
            'server_uuid' => FIXTURE_GUEST_UUID,
        ]);

    expect($response->json('message'))
        ->toContain('db-prod, 203.0.113.9, UUID '.OTHER_GUEST)
        ->toContain(FIXTURE_GUEST_UUID);
    assertNothingRestored();

    $this->postJson($this->restoreUrl, ['confirm_guest' => true])->assertNoContent();

    Queue::assertPushed(MonitorBackupRestorationJob::class);
    expect($this->server->fresh()->smbios_uuid)->toBe(FIXTURE_GUEST_UUID)
        ->and(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_RESTORED)->sole()->properties['confirmed_guest'])->toBe(OTHER_GUEST);

    // The same VM's other backups are the server's too then.
    $this->server->refresh()->update(['lifecycle' => ServerLifecycle::READY]);
    $this->actingAs($this->user)->postJson($this->restoreUrl)->assertNoContent();
});

it('lets an integration confirm it', function (): void {
    fakeArchivedGuest(OTHER_GUEST_CONFIG);
    $token = app(CreateApplicationTokenService::class)->handle($this->admin, 'billing', ['*'])->plainTextToken;
    $url = "/api/application/v1/servers/{$this->server->uuid}/backups/{$this->backup->uuid}/restore";

    $this->withToken($token)->postJson($url)->assertConflict();
    $this->withToken($token)->postJson($url, ['confirm_guest' => true])->assertNoContent();
});

it('still restores what was backed up before an administrator took another VM as the server\'s', function (): void {
    $this->server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, ['vmid' => 100, 'node' => $this->node->name]);
    fakeArchivedGuest('smbios1: uuid='.FIXTURE_GUEST_UUID, overrides: [
        '*/config' => Http::response(serverConfigFixture(['smbios1' => 'uuid='.OTHER_GUEST])),
    ]);

    $this->actingAs($this->admin)->postJson("/api/admin/servers/{$this->server->uuid}/confirm-guest")->assertNoContent();
    expect($this->server->fresh()->smbios_uuid)->toBe(OTHER_GUEST);

    $this->actingAs($this->user)->postJson($this->restoreUrl)->assertNoContent();
});

it('does not guess about a backup without a UUID', function (): void {
    fakeArchivedGuest('name: web-01');

    $this->actingAs($this->user)->postJson($this->restoreUrl)->assertJsonPath('code', 'backup_not_recognized');
    $response = $this->actingAs($this->admin)->postJson($this->restoreUrl)->assertConflict();
    expect($response->json('message'))->toContain('web-01, no UUID');
    assertNothingRestored();

    $this->postJson($this->restoreUrl, ['confirm_guest' => true])->assertNoContent();
});

it('does not guess for a server whose VM is gone and never had its UUID recorded', function (): void {
    $this->server->forceFill(['smbios_uuid' => null, 'former_smbios_uuids' => null])->save();
    fakeArchivedGuest(OTHER_GUEST_CONFIG, overrides: [
        '*/config' => Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist\n"], 500),
    ]);

    $this->actingAs($this->user)->postJson($this->restoreUrl)->assertJsonPath('code', 'backup_not_recognized');
});

it('restores nothing when the archive\'s config can\'t be read, and says why to an administrator', function (string $config, ?string $error, string $reason): void {
    fakeArchivedGuest($config, $error);

    $response = $this->actingAs($this->user)->postJson($this->restoreUrl)->assertConflict()->assertJsonPath('code', 'backup_unreadable');
    expect($response->json('message'))->not->toContain($reason);

    $response = $this->actingAs($this->admin)->postJson($this->restoreUrl, ['confirm_guest' => true])->assertConflict();
    expect($response->json('message'))->toContain($reason);
    assertNothingRestored();
})->with([
    'refused' => ['', 'zstd: error 70 : premature end', 'premature end'],
    'empty' => ['', null, 'no VM configuration'],
]);

it('does not blame the backup when the node\'s Proxmox does not answer', function (): void {
    fakeArchivedGuest('', 'Connection refused', 595);

    $this->actingAs($this->user)->postJson($this->restoreUrl)
        ->assertStatus(503)
        ->assertJsonPath('code', fn (string $code) => $code !== 'backup_unreadable');
});

it('records whose VM it is when the backup is made', function (): void {
    $this->backup->update(['file_name' => null, 'completed_at' => null]);
    fakeArchivedGuest(OTHER_GUEST_CONFIG, overrides: [
        '*/content?content=backup*' => Http::response(['data' => [[
            'volid' => 'local:backup/'.IDENTITY_ARCHIVE, 'format' => 'vma.zst', 'size' => 500, 'ctime' => now()->timestamp, 'vmid' => 100,
        ]]]),
        '*/tasks/*/status' => Http::response(taskStatusFixture(['type' => 'vzdump', 'exitstatus' => 'OK'])),
        '*/tasks/*/log*' => Http::response(['data' => [['n' => 1, 't' => "INFO: creating vzdump archive '/mnt/dump/".IDENTITY_ARCHIVE."'"]]]),
    ]);

    app()->call([new MonitorBackupJob($this->backup, 'UPID:backup'), 'handle']);

    expect($this->backup->fresh())->completed_at->not->toBeNull()->guest_uuid->toBe(OTHER_GUEST)
        ->isOfUnknownGuest()->toBeTrue();
});

it('looks up whose VM older backups are of, and asks once a day about one that does not say', function (): void {
    $check = fn () => app()->call([new CheckBackupArchivesJob($this->server->storage_id), 'handle']);
    $reads = fn () => Http::recorded(fn (Request $request) => str_contains($request->url(), 'extractconfig'))->count();

    $config = 'name: web-01';
    fakeArchivedGuest('', overrides: ['*/vzdump/extractconfig*' => function () use (&$config) {
        return Http::response(['data' => $config]);
    }]);
    $check();
    $check();
    expect($reads())->toBe(1);

    $this->travel(25)->hours();
    $config = 'smbios1: uuid='.FIXTURE_GUEST_UUID;
    $check();
    $check();

    expect($reads())->toBe(2)
        ->and($this->backup->fresh())->guest_uuid->toBe(FIXTURE_GUEST_UUID)->isOfUnknownGuest()->toBeFalse();
});
