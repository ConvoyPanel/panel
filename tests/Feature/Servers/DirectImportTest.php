<?php

use App\Enums\Image\ImageDiskRole;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Models\NetworkInterface;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\ServerBuildService;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The create call is where a stored profile becomes a real machine.
 *
 * A clone inherited every hardware setting from the template it copied, so the
 * panel never had to be right about any of them. There is nothing to inherit
 * here: whatever this payload omits, the guest does without -- which is why the
 * assertions below are about the exact arguments, not about the call
 * succeeding.
 */
function makeImageVersion(
    array $hardware = [],
    string $ostype = 'l26',
    bool $withVarstore = false,
    array $systemOptions = [],
    array $varstoreOptions = [],
) {
    $group = ImageGroup::create(['name' => 'Ubuntu']);

    $definition = ImageDefinition::create([
        'image_group_id' => $group->id,
        'name' => 'Ubuntu 24.04',
        'ostype' => $ostype,
        'hardware' => $hardware,
    ]);

    $disks = [[
        'slot' => 'scsi0',
        'role' => ImageDiskRole::SYSTEM->value,
        'url' => 'https://example.invalid/disk.qcow2',
        'path' => null,
        'sha256' => str_repeat('a', 64),
        'size' => 600 * 1024 * 1024,
        'virtual_size' => 8 * 1024 ** 3,
        'format' => 'qcow2',
        'options' => $systemOptions,
    ]];

    if ($withVarstore) {
        $disks[] = [
            'slot' => 'efidisk0',
            'role' => ImageDiskRole::EFIVARS->value,
            'url' => 'https://example.invalid/vars.qcow2',
            'path' => null,
            'sha256' => str_repeat('b', 64),
            'size' => 528 * 1024,
            'virtual_size' => 528 * 1024,
            'format' => 'qcow2',
            'options' => $varstoreOptions,
        ];
    }

    return $definition->versions()->create(['version' => '1.0.0', 'disks' => $disks]);
}

/** Capture the body of the guest-create request. */
function capturedCreatePayload(callable $build): array
{
    $captured = [];

    Http::fake(['*/api2/json/nodes/*/qemu' => function ($request) use (&$captured) {
        $captured = $request->data();

        return Http::response(['data' => 'UPID:create']);
    }]);

    $build();

    return $captured;
}

it('assembles the guest from the stored profile instead of cloning', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload['vmid'])->toBe($server->vmid)
        ->and($payload['ostype'])->toBe('l26')
        // Straight out of the OS default: nobody typed these, and a guest whose
        // scsihw is wrong does not find its root disk.
        ->and($payload['scsihw'])->toBe('virtio-scsi-single')
        ->and($payload['machine'])->toBe('q35')
        ->and($payload['bios'])->toBe('seabios');
});

it('imports the system disk at the source size and lets the resize grow it', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    // Size 0 means "take the source's size". Naming a size here would be a
    // request to shrink whenever the plan is smaller, which Proxmox refuses.
    expect($payload['scsi0'])->toBe("{$server->storage->name}:0,import-from=local:import/image.qcow2")
        ->and($payload['boot'])->toBe('order=scsi0');
});

it('ships the varstore verbatim for an OVMF image', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion(ostype: 'win11', withVarstore: true);

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [
            ImageDiskRole::SYSTEM->value => 'local:import/disk.qcow2',
            ImageDiskRole::EFIVARS->value => 'local:import/vars.qcow2',
        ]));

    // Imported, never regenerated: the varstore holds the boot entry and the
    // enrolled Secure Boot keys, and a fresh one leaves Windows unbootable.
    expect($payload['efidisk0'])->toContain('import-from=local:import/vars.qcow2')
        ->and($payload['bios'])->toBe('ovmf');
});

it('omits the varstore entirely when the image has none', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload)->not->toHaveKey('efidisk0');
});

it('gives the guest a cloud-init drive on the slot the profile names', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion(['cloudinit_slot' => 'ide2']);

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload['ide2'])->toBe("{$server->storage->name}:cloudinit")
        // The slot names are the panel's own bookkeeping and mean nothing to
        // Proxmox, so sending them would fail the call outright.
        ->and($payload)->not->toHaveKey('cloudinit_slot')
        ->and($payload)->not->toHaveKey('boot_disk_slot');
});

it('lets a definition override a default it disagrees with', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion(['scsihw' => 'virtio-scsi-pci', 'boot_disk_slot' => 'virtio0']);

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload['scsihw'])->toBe('virtio-scsi-pci')
        ->and($payload)->toHaveKey('virtio0')
        ->and($payload['boot'])->toBe('order=virtio0');
});

it('refuses to build a version with no system disk', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion();

    Http::fake(['*' => Http::response(['data' => 'UPID:create'])]);

    expect(fn () => app(ProxmoxServerClient::class)->setServer($server)->create($version, []))
        ->toThrow(ConflictHttpException::class);
});

it('passes on the settings the image itself was built with', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion(
        ostype: 'win11',
        withVarstore: true,
        systemOptions: ['discard' => 'on', 'ssd' => 1],
        varstoreOptions: ['efitype' => '4m', 'pre-enrolled-keys' => 1, 'ms-cert' => '2023k'],
    );

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [
            ImageDiskRole::SYSTEM->value => 'local:import/disk.qcow2',
            ImageDiskRole::EFIVARS->value => 'local:import/vars.qcow2',
        ]));

    // These describe the disk that was built, not the node it lands on.
    // Dropping `discard` costs the guest TRIM on a thin volume; dropping
    // `pre-enrolled-keys` and `ms-cert` changes the Secure Boot state the
    // image was sealed with.
    expect($payload['scsi0'])->toBe(
        "{$server->storage->name}:0,import-from=local:import/disk.qcow2,discard=on,ssd=1",
    )->and($payload['efidisk0'])->toBe(
        "{$server->storage->name}:0,import-from=local:import/vars.qcow2,efitype=4m,pre-enrolled-keys=1,ms-cert=2023k",
    );
});

/**
 * The catalogue says a Windows guest needs a TPM by carrying `tpm: v2.0` in its
 * hardware and shipping no `tpmstate0` disk, because the state volume has to be
 * unique per guest: the image is generalized, and a shared state file would give
 * every VM built from it the same endorsement key.
 *
 * Proxmox has no `tpm` parameter, so the value cannot be forwarded. It names a
 * volume to allocate. Dropping it instead is what these pin against: Server 2025
 * requires a TPM to boot, and a guest that silently has none fails at first
 * power-on, long after the import that caused it.
 */
it('allocates a fresh tpmstate volume when the profile asks for a TPM', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion(['tpm' => 'v2.0'], ostype: 'win11');

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload['tpmstate0'])->toBe("{$server->storage->name}:0,version=v2.0")
        // Allocated, not imported: there is no file to import from.
        ->and($payload['tpmstate0'])->not->toContain('import-from')
        // And it must never reach Proxmox as a setting, which would 400 the create.
        ->and($payload)->not->toHaveKey('tpm');
});

it('gives a guest no tpmstate when the profile does not ask for one', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ProxmoxServerClient::class)
        ->setServer($server)
        ->create($version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload)->not->toHaveKey('tpmstate0');
});

/**
 * A clone inherited `net0` from its template, so the panel only ever corrected
 * a NIC that was already there. An imported guest has only what the create
 * call gives it, and the configure step's network sync has no NIC to correct.
 * Without these the guest is built, boots, and has no network.
 */
it('creates the guest with a NIC on the server\'s bridge', function () {
    [, $node, $server] = createServerModel();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr1']);
    $server->update(['network_interface_id' => $interface->id]);
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ServerBuildService::class)
        ->build($server, $version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload['net0'])->toBe('virtio,bridge=vmbr1,firewall=1');
});

it('tags the NIC the way the network sync would on a VLAN-aware bridge', function () {
    [, $node, $server] = createServerModel();
    $interface = NetworkInterface::create([
        'node_id' => $node->id,
        'name' => 'vmbr1',
        'is_vlan_aware' => true,
        'vlan_tag' => 42,
    ]);
    $server->update(['network_interface_id' => $interface->id, 'vlan_tag' => 123]);
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ServerBuildService::class)
        ->build($server, $version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload['net0'])->toBe('virtio,bridge=vmbr1,tag=123,firewall=1');
});

it('puts the NIC on the bridge of the address\'s pool, with its MAC', function () {
    [, $node, $server] = createServerModel();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($interface);
    $block = AddressBlock::factory()->create([
        'address_block_group_id' => $group->id,
        'mac_address' => 'BC:24:11:87:BF:59',
    ]);
    Address::factory()->create(['address_block_id' => $block->id, 'server_id' => $server->id]);
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ServerBuildService::class)
        ->build($server, $version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload['net0'])->toBe('virtio=BC:24:11:87:BF:59,bridge=vmbr0,firewall=1');
});

it('records the slot the system disk is imported into on the primary disk', function () {
    [, , $server] = createServerModel();
    $server->disks()->create(['storage_id' => $server->storage_id, 'size' => $server->disk, 'is_primary' => true, 'disk_index' => 0]);
    $version = makeImageVersion(hardware: ['boot_disk_slot' => 'virtio0']);

    $payload = capturedCreatePayload(fn () => app(ServerBuildService::class)
        ->build($server, $version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    // Without it the disk table showed the primary as pending forever.
    expect($payload)->toHaveKey('virtio0')
        ->and($server->disks()->where('is_primary', true)->value('interface'))->toBe('virtio0');
});

it('creates no NIC when the server has no bridge to attach one to', function () {
    [, , $server] = createServerModel();
    $version = makeImageVersion();

    $payload = capturedCreatePayload(fn () => app(ServerBuildService::class)
        ->build($server, $version, [ImageDiskRole::SYSTEM->value => 'local:import/image.qcow2']));

    expect($payload)->not->toHaveKey('net0');
});

/*
 * Without `purge` a destroyed guest's VMID stays in the backup jobs, replication jobs and HA
 * resources that named it, and the next guest given that VMID inherits them.
 */
it('purges a deleted guest\'s VMID from Proxmox\'s jobs, through the query string', function () {
    [, , $server] = createServerModel();
    Http::fake(['*' => Http::response(['data' => 'UPID:destroy'], 200)]);

    app(ProxmoxServerClient::class)->setServer($server)->delete();

    Http::assertSent(function ($request) use ($server) {
        expect($request->method())->toBe('DELETE')
            ->and($request->url())->toEndWith("/qemu/{$server->vmid}?purge=1")
            ->and($request->body())->toBe('');

        return true;
    });
});

/*
 * A disk named for the guest's VMID that its config doesn't list, such as one a failed disk
 * operation left behind, outlived the guest and kept taking up space.
 */
it('destroys a deleted server\'s unreferenced disks when asked', function () {
    [, , $server] = createServerModel();
    Http::fake(['*' => Http::response(['data' => 'UPID:destroy'], 200)]);

    app(ProxmoxServerClient::class)->setServer($server)->delete(destroyUnreferencedDisks: true);

    Http::assertSent(function ($request) use ($server) {
        expect($request->method())->toBe('DELETE')
            ->and($request->url())->toEndWith("/qemu/{$server->vmid}?purge=1&destroy-unreferenced-disks=1")
            ->and($request->body())->toBe('');

        return true;
    });
});
