<?php

use App\Enums\Server\ServerLifecycle;
use App\Models\ImageGroup;
use App\Models\ISO;
use App\Models\Server;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use phpseclib3\Crypt\EC;

it('can rename servers', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/settings/rename",
        [
            'name' => 'advinservers is king',
            'hostname' => 'advinservers.com',
        ],
    );

    $response->assertCreated()
        ->assertJsonPath('data.name', 'advinservers is king')
        ->assertJsonPath('data.hostname', 'advinservers.com');
});

it('can change nameservers', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/network",
        [
            'nameservers' => ['1.1.1.1', '1.0.0.1'],
        ],
    );

    $response->assertOk();
});

it('names the nameserver that is not an address', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $this->actingAs($user)
        ->putJson("/api/client/v1/servers/{$server->uuid}/settings/network", ['nameservers' => ['1.1.1.1', '1.1.1']])
        ->assertJsonValidationErrors(['nameservers.1' => "1.1.1 isn't an IP address."]);
});

it('offers only the groups with an image to install', function (): void {
    [$user, $_, $server] = createServerModel();

    $installable = installableImage();
    installableImage()->versions()->update(['is_active' => false]);
    ImageGroup::create(['name' => 'Empty']);

    $groups = $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/settings/image-groups")
        ->assertOk()
        ->json('data.*.uuid');

    expect($groups)->toBe([$installable->group->uuid]);
});

it('says so when the image was deleted while the form was open', function (): void {
    [$user, $_, $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    $this->actingAs($user)
        ->postJson("/api/client/v1/servers/{$server->uuid}/settings/reinstall", [
            'image_uuid' => (string) Str::uuid(),
            'account_password' => 'a long password',
            'should_start_on_completion' => true,
        ])
        ->assertJsonValidationErrors(['image_uuid' => "This image isn't available any more. Choose another."]);
});

it('can fetch sshkeys', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->getJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
    );

    $response->assertOk();
});

it('can change server passwords', function (): void {
    fakeProxmox(['*/agent/*' => Http::response(['data' => null, 'message' => 'VM 104 is not running'], 500)]);

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->withSession(confirmedSession())->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        [
            'type' => 'password',
            'password' => 'Advinservers is king!123',
        ],
    );

    // One that is off gets it from cloud-init at its next boot.
    $response->assertOk()->assertJsonPath('data.is_applied', false);
    expect(sentCipassword())->toBeTrue();
});

it('cannot change server passwords without a confirmed identity', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        [
            'type' => 'password',
            'password' => 'Advinservers is king!123',
        ],
    );

    $response->assertForbidden();
});

it('does not gate ssh keys behind identity confirmation', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        [
            'type' => 'ssh_keys',
            'ssh_keys' => '',
        ],
    );

    $response->assertOk();
});

it('accepts ssh keys separated by either kind of line break', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();
    $keys = collect([1, 2])
        ->map(fn () => EC::createKey('Ed25519')->getPublicKey()->toString('OpenSSH'))
        ->implode("\r\n");

    $this->actingAs($user)->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        ['type' => 'ssh_keys', 'ssh_keys' => $keys."\n\n"],
    )->assertOk();
});

it('says which key is wrong, and names a private key', function (string $wrong, string $message): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();
    $key = EC::createKey('Ed25519')->getPublicKey()->toString('OpenSSH');

    $this->actingAs($user)->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        ['type' => 'ssh_keys', 'ssh_keys' => $key."\n".$wrong],
    )->assertUnprocessable()->assertJsonValidationErrors(['ssh_keys' => $message]);
})->with([
    'a word' => ['hello', "Key 2 isn't a valid SSH public key."],
    'a private key' => [
        "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1r\n-----END OPENSSH PRIVATE KEY-----",
        'That is a private key. Use the contents of the .pub file instead.',
    ],
]);

it('rejects anything that is not a list of OpenSSH public keys', function (mixed $keys): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $this->actingAs($user)->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        ['type' => 'ssh_keys', 'ssh_keys' => $keys],
    )->assertUnprocessable()->assertJsonValidationErrorFor('ssh_keys');
})->with([
    'not a key' => ['not a key'],
    'a valid key and a bad one' => [fn () => EC::createKey('Ed25519')->getPublicKey()->toString('OpenSSH')."\nnot a key"],
    // OpenSSH doesn't read a bare DER key.
    'a DER key' => [fn () => preg_replace('/-----.*?-----|\s/', '', EC::createKey('Ed25519')->getPublicKey()->toString('PKCS8'))],
    'too long' => [fn () => str_repeat('a', 65537)],
    'a list' => [['not a string']],
]);

it('rejects passwords the guest OS policy would not accept', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->withSession(confirmedSession())->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        [
            'type' => 'password',
            'password' => 'alllowercase',
        ],
    );

    // The message has to be the sentence, not the `validation.password.default` key it
    // used to leak when the only translations lived in a locale nothing loaded.
    $response->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('validation.password.default', ['attribute' => 'password']));
});

/**
 * A server installed from a Windows image, and a confirmed session to change its password in.
 *
 * @return array{0: User, 1: Server}
 */
function windowsServer(): array
{
    [$user, $_, $server] = createServerModel();
    $image = installableImage();
    $image->update(['name' => 'Windows Server 2025', 'ostype' => 'win11']);
    $server->update(['image_definition_id' => $image->id]);

    return [$user, $server->refresh()];
}

function setWindowsPassword(User $user, Server $server, string $password = 'Correct-Horse-9!'): TestResponse
{
    return test()->actingAs($user)->withSession(confirmedSession())->putJson(
        "/api/client/v1/servers/{$server->uuid}/settings/auth",
        ['type' => 'password', 'password' => $password],
    );
}

function sentCipassword(): bool
{
    return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/config')
        && $request->method() === 'PUT'
        && isset($request->data()['cipassword']))->isNotEmpty();
}

it('sets a Windows password at once through the guest agent', function (): void {
    fakeProxmox(['*/agent/set-user-password' => Http::response(['data' => ['result' => []]])]);
    [$user, $server] = windowsServer();

    setWindowsPassword($user, $server)
        ->assertOk()
        ->assertJsonPath('data.is_applied', true);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/agent/set-user-password')
        && $request['username'] === 'Administrator'
        && $request['password'] === 'Correct-Horse-9!');
    // Still stored for cloud-init, and put on the drive now so a cloudbase-init run that is
    // still to come this boot can't set the old password over it.
    expect(sentCipassword())->toBeTrue();
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/cloudinit') && $request->method() === 'PUT');
});

it('saves a Windows password for the next boot when the guest agent is not running', function (string $message): void {
    fakeProxmox(['*/agent/set-user-password' => Http::response(['data' => null, 'message' => $message], 500)]);
    [$user, $server] = windowsServer();

    setWindowsPassword($user, $server)
        ->assertOk()
        ->assertJsonPath('data.is_applied', false);

    expect(sentCipassword())->toBeTrue();
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/cloudinit') && $request->method() === 'PUT');
})->with([
    'agent not running' => "QEMU guest agent is not running\n",
    'server off' => "VM 104 is not running\n",
    'agent off in the config' => "No QEMU guest agent configured\n",
]);

it('tries a timed-out guest agent once more', function (): void {
    $timeout = ['data' => null, 'message' => "VM 104 qmp command 'guest-set-user-password' failed - got timeout\n"];
    fakeProxmox(['*/agent/set-user-password' => Http::sequence()
        ->push($timeout, 500)
        ->push(['data' => ['result' => []]])]);
    [$user, $server] = windowsServer();

    setWindowsPassword($user, $server)->assertJsonPath('data.is_applied', true);

    expect(Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/agent/set-user-password')))->toHaveCount(2);
});

it('falls back to the next boot when the guest agent times out twice', function (): void {
    $timeout = ['data' => null, 'message' => "VM 104 qmp command 'guest-set-user-password' failed - got timeout\n"];
    fakeProxmox(['*/agent/set-user-password' => Http::sequence()
        ->push($timeout, 500)
        ->push($timeout, 500)
        ->push(['data' => ['result' => []]])]);
    [$user, $server] = windowsServer();

    setWindowsPassword($user, $server)->assertJsonPath('data.is_applied', false);

    expect(Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/agent/set-user-password')))->toHaveCount(2)
        ->and(sentCipassword())->toBeTrue();
});

it('does not store a password Windows refuses', function (): void {
    fakeProxmox(['*/agent/set-user-password' => Http::response([
        'data' => null,
        'message' => "Agent error: failed to set password: The password does not meet the password policy requirements.\n",
    ], 500)]);
    [$user, $server] = windowsServer();

    setWindowsPassword($user, $server)
        ->assertUnprocessable()
        ->assertJsonPath('errors.password.0', 'Windows refused this password: failed to set password: The password does not meet the password policy requirements.');

    expect(sentCipassword())->toBeFalse();
});

it('checks a Windows password against Windows rules before setting it', function (): void {
    fakeProxmox();
    [$user, $server] = windowsServer();

    setWindowsPassword($user, $server, 'Administrator-9!')
        ->assertUnprocessable()
        ->assertJsonPath('errors.password', ["Can't contain the account name Administrator"]);

    Http::assertNothingSent();
});

it('can fetch available ISOs', function (): void {
    fakeProxmox(['*/pending' => Http::response(['data' => []])]);

    [$user, $_, $server] = createServerModel();

    ISO::factory()->count(10)->create(['is_admin_only' => false]);

    $response = $this->actingAs($user)->getJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/isos",
    );

    $response->assertOk();
});

it('can\'t mount hidden ISOs as non-admin user', function (): void {
    [$user, $_, $server] = createServerModel();

    $iso = ISO::factory()->create(['is_admin_only' => true]);

    $response = $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/isos/{$iso->uuid}/mount",
    );

    $response->assertStatus(403);
});

it('can\'t unmount a hidden ISO as a non-admin user', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $iso = ISO::factory()->create(['is_admin_only' => true]);

    $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/isos/{$iso->uuid}/unmount",
    )->assertStatus(403);
});

it('returns every device with the boot ordering over them', function (): void {
    // Nested DataCollections inherit the global `data` wrap, which would hand the
    // client {"data": [...]} where it expects a list to iterate over.
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->getJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/storage",
    );

    // The fixture is one sata disk plus the cloud-init drive, with only the
    // disk in the boot order -- so the devices list is strictly larger than the
    // ordering, which is the whole point of the shape.
    $response->assertOk()
        ->assertJsonPath('data.devices.0.interface', 'sata0')
        ->assertJsonPath('data.devices.0.media', 'disk')
        ->assertJsonPath('data.devices.1.interface', 'ide0')
        ->assertJsonPath('data.boot_order', ['sata0']);

    expect($response->json('data.devices'))->toBeList()
        ->and($response->json('data.boot_order'))->toBeList();
});

it('reads back every device in a multi-device boot order', function (): void {
    // PVE separates the devices inside `order=` with `;` and ends the property
    // with `,`. Reading only as far as the first `;` returned a one-device boot
    // order no matter what was saved, so switching a second device on and
    // saving it came straight back off on the next read.
    fakeProxmox([
        '*/config' => Http::response(serverConfigFixture(['boot' => 'order=ide0;sata0']), 200),
    ]);

    [$user, $_, $server] = createServerModel();

    $this->actingAs($user)->getJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/storage",
    )
        ->assertOk()
        ->assertJsonPath('data.boot_order', ['ide0', 'sata0']);
});

it('keeps the boot order when a legacy entry precedes it', function (): void {
    fakeProxmox([
        '*/config' => Http::response(serverConfigFixture(['boot' => 'legacy=dc,order=sata0;ide0']), 200),
    ]);

    [$user, $_, $server] = createServerModel();

    $this->actingAs($user)->getJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/storage",
    )
        ->assertOk()
        ->assertJsonPath('data.boot_order', ['sata0', 'ide0']);
});

it('narrows a device down to the fields the client can act on', function (): void {
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->getJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/storage",
    );

    // `sata0: local-lvm:vm-608782004-disk-0,discard=on,size=4712M,ssd=1`
    $response->assertOk()
        ->assertJsonPath('data.devices.0.volume', 'local-lvm:vm-608782004-disk-0')
        ->assertJsonPath('data.devices.0.is_emulating_ssd', true)
        ->assertJsonPath('data.devices.0.discard_mode', 'on')
        ->assertJsonPath('data.devices.0.is_cloudinit_drive', false)
        ->assertJsonPath('data.devices.0.media_name', null);

    // PVE's host-identifying plumbing has no business on a client screen.
    expect($response->json('data.devices.0'))
        ->not->toHaveKeys(['wwn', 'serial', 'vendor', 'model']);
});

it('marks the cloud-init drive rather than calling it a CD-ROM', function (): void {
    // `ide0: local-lvm:vm-608782004-cloudinit,media=cdrom,size=4M` -- the 4 MiB
    // device that shows up unexplained on nearly every server.
    fakeProxmox();

    [$user, $_, $server] = createServerModel();

    $response = $this->actingAs($user)->getJson(
        "/api/client/v1/servers/{$server->uuid}/settings/hardware/storage",
    );

    $response->assertOk()
        ->assertJsonPath('data.devices.1.media', 'cdrom')
        ->assertJsonPath('data.devices.1.is_cloudinit_drive', true)
        ->assertJsonPath('data.devices.1.media_name', null);
});

it('marks the cloud-init drive on a directory storage too', function (): void {
    fakeProxmox(['*/config' => Http::response(serverConfigFixture([
        'ide0' => 'local:102/vm-102-cloudinit.qcow2,media=cdrom,size=4M',
    ]))]);
    [$user, , $server] = createServerModel();

    $this->actingAs($user)->getJson("/api/client/v1/servers/{$server->uuid}/settings/hardware/storage")
        ->assertOk()
        ->assertJsonPath('data.devices.1.is_cloudinit_drive', true)
        ->assertJsonPath('data.devices.1.media_name', null);
});
