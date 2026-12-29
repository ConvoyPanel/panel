<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function fakeHardware(array $config, array $pending = []): void
{
    Http::fake([
        '*/pending' => Http::response(['data' => $pending]),
        '*/config' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['data' => $config + ['digest' => 'abc']])
            : Http::response(['data' => null]),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);
}

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    [, , $this->server] = createServerModel();
    $this->server->update(['lifecycle' => ServerLifecycle::READY]);
    $this->url = "/api/admin/servers/{$this->server->uuid}/settings/hardware";
});

it('reads the CPU type, start on boot and agent from the guest', function (): void {
    fakeHardware(['cpu' => 'cputype=host,flags=+aes', 'onboot' => 1, 'agent' => 'enabled=1,fstrim_cloned_disks=1'], [
        ['key' => 'cpu', 'value' => 'host', 'pending' => 'x86-64-v3'],
    ]);

    $this->actingAs($this->admin)->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('data.cpu_type', 'host')
        ->assertJsonPath('data.start_on_boot', true)
        ->assertJsonPath('data.qemu_agent', true)
        ->assertJsonPath('data.has_pending_changes', true);
});

it('changes only what was asked, keeps the other options, and remembers it for a rebuild', function (): void {
    fakeHardware(['cpu' => 'host,flags=+aes', 'agent' => 'enabled=1,fstrim_cloned_disks=1']);

    $this->actingAs($this->admin)->patchJson($this->url, [
        'cpu_type' => 'x86-64-v2-AES',
        'start_on_boot' => true,
        'qemu_agent' => true,
    ])->assertOk();

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/config')
        && $request['cpu'] === 'x86-64-v2-AES,flags=+aes'
        && $request['onboot'] === 1
        && ! isset($request['agent'])
        && $request['digest'] === 'abc');

    expect($this->server->refresh()->hardware_overrides)->toBe(['cpu' => 'x86-64-v2-AES,flags=+aes', 'onboot' => 1])
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_HARDWARE_UPDATED)->sole()->properties['changed'])
        ->toBe(['cpu_type', 'start_on_boot']);
});

it('turns the agent off without losing its other options', function (): void {
    fakeHardware(['cpu' => 'kvm64', 'agent' => 'enabled=1,type=virtio']);

    $this->actingAs($this->admin)->patchJson($this->url, ['qemu_agent' => false])->assertOk();

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request['agent'] === 'enabled=0,type=virtio');
});

it('refuses a CPU type that isn\'t a model name', function (): void {
    fakeHardware(['cpu' => 'host']);

    $this->actingAs($this->admin)->patchJson($this->url, ['cpu_type' => 'host,flags=+pcid'])
        ->assertJsonValidationErrors(['cpu_type' => 'Use a CPU model name, such as host or x86-64-v2-AES.']);
});

it("passes on Proxmox's reason for refusing a CPU model", function (): void {
    Http::fake([
        '*/config' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['data' => ['cpu' => 'host', 'digest' => 'abc']])
            : Http::response(['data' => null, 'message' => "Built-in cputype 'pentium-99' is not defined (missing 'custom-' prefix?)\n"], 500),
    ]);

    $this->actingAs($this->admin)->patchJson($this->url, ['cpu_type' => 'pentium-99'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.cpu_type.0', "Proxmox refused the CPU model: Built-in cputype 'pentium-99' is not defined (missing 'custom-' prefix?)");

    expect($this->server->refresh()->hardware_overrides)->toBeNull();
});
