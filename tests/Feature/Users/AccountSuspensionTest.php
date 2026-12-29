<?php

use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\SessionRecord;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Users\UserSuspensionService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    [$this->owner, $this->node, $this->server] = createServerModel();
});

function fakeRunningGuest(): void
{
    fakeProxmox(['*/status/current' => Http::response(['data' => [
        'status' => 'running', 'uptime' => 60, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0,
    ]])]);
}

function suspendAccount(User $admin, User $user)
{
    return test()->actingAs($admin)->postJson("/api/admin/users/{$user->id}/suspend");
}

it('suspends the account, signs it out and suspends its servers', function (): void {
    fakeRunningGuest();
    SessionRecord::query()->create([
        'session_id' => 'owner-device',
        'user_id' => $this->owner->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0',
        'last_active_at' => now(),
    ]);

    suspendAccount($this->admin, $this->owner)
        ->assertOk()
        ->assertJsonPath('meta.failed_servers', [])
        ->assertJsonPath('data.suspended_at', fn ($value) => $value !== null);

    $server = $this->server->fresh();
    expect($this->owner->fresh()->isSuspended())->toBeTrue()
        ->and($server->isSuspended())->toBeTrue()
        ->and($server->is_suspended_with_owner)->toBeTrue()
        ->and(SessionRecord::query()->where('user_id', $this->owner->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_USER_SUSPENDED)->exists())->toBeTrue();
});

it('lifts only the server suspensions that came with the account', function (): void {
    fakeRunningGuest();
    $other = Server::factory()->create(['user_id' => $this->owner->id, 'node_id' => $this->node->id, 'suspended_at' => now()]);

    suspendAccount($this->admin, $this->owner)->assertOk();

    $this->actingAs($this->admin)
        ->postJson("/api/admin/users/{$this->owner->id}/unsuspend")
        ->assertOk();

    expect($this->owner->fresh()->isSuspended())->toBeFalse()
        ->and($this->server->fresh()->isSuspended())->toBeFalse()
        ->and($other->fresh()->isSuspended())->toBeTrue();
});

it('gives the reason to the owner on each server, and to webhooks', function (): void {
    fakeRunningGuest();
    [, , $other] = createServerModel(['user_id' => $this->owner->id]);
    $other->update(['suspended_at' => now(), 'suspension_reason' => 'Port scanning.']);
    $webhook = Webhook::create(['url' => 'https://hooks.example.com', 'secret' => 'whsec_test', 'events' => ['server.suspended']]);
    $suspend = fn (?string $reason) => $this->actingAs($this->admin)
        ->postJson("/api/admin/users/{$this->owner->id}/suspend", ['reason' => $reason])
        ->assertOk()
        ->assertJsonPath('meta.failed_servers', []);

    $suspend('Invoice 1042 is unpaid.');

    expect($this->server->fresh()->suspension_reason)->toBe('Invoice 1042 is unpaid.')
        ->and($other->fresh()->suspension_reason)->toBe('Port scanning.')
        ->and($webhook->deliveries()->sole()->payload['data'])
        ->reason->toBe('Invoice 1042 is unpaid.')
        ->server->id->toBe($this->server->id)
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_USER_SUSPENDED)->latest('id')->first()->properties)
        ->toMatchArray(['reason' => 'Invoice 1042 is unpaid.']);

    // Said again with another one. Left out, it stays.
    $suspend('Invoices 1042 and 1051 are unpaid.');
    $suspend(null);

    expect($this->server->fresh()->suspension_reason)->toBe('Invoices 1042 and 1051 are unpaid.')
        ->and($other->fresh()->suspension_reason)->toBe('Port scanning.');
});

it('reports a server that is being moved instead of starting it with the account', function (): void {
    fakeRunningGuest();
    suspendAccount($this->admin, $this->owner)->assertOk();
    $this->server->refresh()->update(['lifecycle' => ServerLifecycle::MIGRATING]);

    $this->actingAs($this->admin)
        ->postJson("/api/admin/users/{$this->owner->id}/unsuspend")
        ->assertOk()
        ->assertJsonPath('meta.failed_servers.0.uuid', $this->server->uuid);

    expect($this->server->fresh())->isSuspended()->toBeTrue()->is_suspended_with_owner->toBeTrue();
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/status/start'));
});

it('reports a server whose node did not take the suspension', function (): void {
    Http::fake(['*' => Http::response(['errors' => 'down'], 500)]);

    suspendAccount($this->admin, $this->owner)
        ->assertOk()
        ->assertJsonPath('meta.failed_servers.0.uuid', $this->server->uuid);

    expect($this->owner->fresh()->isSuspended())->toBeTrue()
        ->and($this->server->fresh()->isSuspended())->toBeFalse();
});

it('suspends a server with no guest without asking its node', function (): void {
    Http::fake(['*' => Http::response(['errors' => 'down'], 500)]);
    $this->server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    suspendAccount($this->admin, $this->owner)
        ->assertOk()
        ->assertJsonPath('meta.failed_servers', []);

    expect($this->server->fresh()->isSuspended())->toBeTrue();
});

it('turns a suspended account away from the API and the login form', function (): void {
    fakeRunningGuest();
    $this->owner->update(['password' => 'Sup3rSecret!']);
    $token = $this->owner->createToken('cli', ApiKeyType::ACCOUNT)->plainTextToken;

    // Through the service, so the test client isn't already signed in as the admin.
    app(UserSuspensionService::class)->suspend($this->owner);

    $this->postJson('/api/auth/login', [
        'email' => $this->owner->email,
        'password' => 'Sup3rSecret!',
    ])->assertStatus(422)->assertJsonPath('errors.email.0', 'This account is suspended.');

    $this->assertGuest();

    $this->withToken($token)->getJson('/api/client/v1/servers')->assertForbidden();
});

it('says an account is suspended only once the password was right', function (): void {
    $user = User::factory()->create(['password' => 'Sup3rSecret!', 'suspended_at' => now()]);
    secondFactorPasskey($user);

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Invalid email or password.');

    // Before the second factor rather than after it.
    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Sup3rSecret!'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'This account is suspended.')
        ->assertSessionMissing('login.id');
});

it('will not give a server to a suspended account', function (): void {
    fakeRunningGuest();
    $other = User::factory()->create(['suspended_at' => now()]);

    $this->actingAs($this->admin)
        ->patchJson("/api/admin/servers/{$this->server->uuid}", ['user_id' => $other->id])
        ->assertJsonValidationErrors('user_id');
});

it('refuses to suspend the signed-in admin', function (): void {
    suspendAccount($this->admin, $this->admin)->assertConflict();
});

it('lists and revokes an account sessions', function (): void {
    $user = User::factory()->create();
    $handler = app('session')->getHandler();

    foreach (['laptop', 'phone'] as $id) {
        SessionRecord::query()->create([
            'session_id' => $id,
            'user_id' => $user->id,
            'ip_address' => '203.0.113.7',
            'user_agent' => 'Mozilla/5.0',
            'last_active_at' => now(),
        ]);
        $handler->write($id, 'live');
    }

    $sessions = $this->actingAs($this->admin)
        ->getJson("/api/admin/users/{$user->id}/sessions")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->json('data');

    $this->actingAs($this->admin)
        ->deleteJson("/api/admin/users/{$user->id}/sessions/{$sessions[0]['id']}")
        ->assertNoContent();

    expect(SessionRecord::query()->where('user_id', $user->id)->count())->toBe(1);

    $this->actingAs($this->admin)
        ->deleteJson("/api/admin/users/{$user->id}/sessions")
        ->assertNoContent();

    expect(SessionRecord::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($handler->read('phone'))->toBe('');
});
