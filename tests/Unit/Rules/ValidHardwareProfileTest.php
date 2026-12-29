<?php

use App\Rules\ValidHardwareProfile;
use App\Services\Anchor\AnchorSchemaService;
use Illuminate\Support\Facades\Validator;

function hardwareErrors(array $hardware): array
{
    return Validator::make(
        ['hardware' => $hardware],
        ['hardware' => [new ValidHardwareProfile]],
    )->errors()->get('hardware');
}

it('accepts a profile Proxmox would accept', function (): void {
    expect(hardwareErrors(['bios' => 'ovmf', 'scsihw' => 'virtio-scsi-single']))->toBeEmpty();
});

it('rejects a value outside Proxmox\'s own enum', function (): void {
    // The enums come from PVE's schema rather than a list maintained here, so
    // this is the node's opinion and not the panel's guess.
    expect(hardwareErrors(['bios' => 'coreboot']))
        ->toHaveCount(1)
        ->and(hardwareErrors(['bios' => 'coreboot'])[0])->toContain('seabios');
});

it('rejects a setting Proxmox does not have', function (): void {
    expect(hardwareErrors(['turbo' => 'yes'])[0])->toContain('does not accept');
});

it('refuses keys the panel writes itself', function (): void {
    // Letting an overlay set these would mean it silently overwriting the disk
    // the image is being imported into, or the identity of the guest.
    foreach (['vmid', 'scsi0', 'efidisk0', 'net0', 'cores', 'sshkeys', 'ostype'] as $key) {
        expect(hardwareErrors([$key => 'anything']))
            ->toHaveCount(1, "expected `{$key}` to be refused")
            ->and(hardwareErrors([$key => 'anything'])[0])->toContain('sets `'.$key.'` itself');
    }
});

it('accepts the cloud-init user an image logs in as', function (): void {
    expect(hardwareErrors(['ciuser' => 'root']))->toBeEmpty();
});

it('accepts the slot keys it owns, and only as slots', function (): void {
    expect(hardwareErrors(['cloudinit_slot' => 'ide2']))->toBeEmpty()
        ->and(hardwareErrors(['boot_disk_slot' => 'scsi0']))->toBeEmpty()
        ->and(hardwareErrors(['cloudinit_slot' => 'local:cloudinit'])[0])->toContain('disk slot');
});

it('takes Proxmox booleans in the shapes Proxmox uses', function (): void {
    expect(hardwareErrors(['numa' => 1]))->toBeEmpty()
        ->and(hardwareErrors(['numa' => '0']))->toBeEmpty()
        ->and(hardwareErrors(['numa' => true]))->toBeEmpty()
        ->and(hardwareErrors(['numa' => 'maybe']))->toHaveCount(1);
});

it('rejects a list where a single value belongs', function (): void {
    expect(hardwareErrors(['machine' => ['q35', 'pc']])[0])->toContain('single value');
});

it('accepts the profile a catalog image arrives with, with no node to ask', function (): void {
    // Every Linux image in the catalog has a serial console, and the image
    // form checks against the bundled copy, so this is what an admin saves.
    expect(hardwareErrors([
        'agent' => 1,
        'bios' => 'seabios',
        'cpu' => 'host',
        'machine' => 'q35',
        'scsihw' => 'virtio-scsi-single',
        'serial0' => 'socket',
    ]))->toBeEmpty();
});

it('matches a numbered setting to the entry Proxmox lists as `name[n]`', function (): void {
    // A node's schema comes straight from PVE's apidoc.js, which has
    // `usb[n]` and `serial[n]` and never `usb0`.
    $schema = Mockery::mock(AnchorSchemaService::class);
    $schema->shouldReceive('forNode')->andReturn([
        'usb[n]' => ['type' => 'string', 'description' => 'Configure an USB device (n is 0 to 4).'],
        'smbios1' => ['type' => 'string'],
    ]);
    app()->instance(AnchorSchemaService::class, $schema);

    expect(hardwareErrors(['usb0' => 'host=1234:5678']))->toBeEmpty()
        ->and(hardwareErrors(['usb3' => 'spice']))->toBeEmpty()
        ->and(hardwareErrors(['usb1' => ['a', 'b']])[0])->toContain('single value')
        // A name that ends in a number of its own is still looked up as itself.
        ->and(hardwareErrors(['smbios1' => 'uuid=0']))->toBeEmpty()
        ->and(hardwareErrors(['vga0' => 'std'])[0])->toContain('does not accept');
});

it('refuses the `name[n]` family name itself', function (): void {
    expect(hardwareErrors(['serial[n]' => 'socket'])[0])->toContain('such as `serial0`')
        ->and(hardwareErrors(['net[n]' => 'virtio'])[0])->toContain('sets `net[n]` itself');
});
