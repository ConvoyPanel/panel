<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use App\Services\Auth\SessionRevocationService;
use App\Services\Servers\ConsoleCloser;
use App\Settings\AuditSettings;
use Illuminate\Support\Facades\Auth;

/*
 * "Sign in as": staff in a customer's account, what the logs say about it, and the way back.
 */

beforeEach(function (): void {
    [$this->customer, , $this->server] = createServerModel();
    $this->customer->update(['name' => 'Wanda Weber']);
    fakeProxmox();
    $this->staff = admin();
    $this->staff->update(['name' => 'Anna Smith']);
});

function signInLink(): string
{
    return test()->postJson('/api/admin/users/'.test()->customer->id.'/generate-sso-token')->assertCreated()->json('data.link');
}

/** Signs staff in as the customer, in the browser they are signed in in. */
function signInAsCustomer(): void
{
    test()->actingAs(test()->staff);
    test()->get(signInLink())->assertRedirect(route('index'));
    test()->assertAuthenticatedAs(test()->customer);
}

/** As the server's customer sees it, in a session of their own. */
function customerActivity(): array
{
    auth()->forgetGuards();
    test()->flushSession();

    return test()->actingAs(test()->customer)
        ->getJson('/api/client/v1/servers/'.test()->server->uuid.'/audit-logs')
        ->assertOk()
        ->json('data.0');
}

function renameServer(): void
{
    $server = test()->server;
    test()->postJson("/api/client/v1/servers/{$server->uuid}/settings/rename", ['name' => 'New name', 'hostname' => $server->hostname])->assertSuccessful();
}

it('says that staff are in the account', function (): void {
    signInAsCustomer();
    $this->getJson('/api/client/v1/user')->assertJsonPath('data.name', 'Wanda Weber')->assertJsonPath('data.is_staff_session', true);

    auth()->forgetGuards();
    $this->flushSession();
    $this->actingAs($this->customer)->getJson('/api/client/v1/user')->assertJsonPath('data.is_staff_session', false);
});

it('records who it was, and in whose account', function (): void {
    signInAsCustomer();
    renameServer();

    $log = AuditLog::query()->where('event', AuditEvent::SERVER_RENAMED)->sole();
    expect($log)->actor_id->toBe($this->staff->id)->actor_label->toBe('Anna Smith')
        ->acted_as_id->toBe($this->customer->id)->acted_as_label->toBe('Wanda Weber')
        ->is_staff_actor->toBeTrue();

    // The sign-in itself.
    expect(AuditLog::query()->where('event', AuditEvent::AUTH_LOGIN_SUCCEEDED)->sole())
        ->actor_id->toBe($this->staff->id)->acted_as_id->toBe($this->customer->id);

    auth()->forgetGuards();
    $this->flushSession();
    $entry = $this->actingAs($this->staff)
        // Found under the customer too, whose account it was.
        ->getJson("/api/admin/audit-logs?filter[event]=server.renamed&filter[actor_id]={$this->customer->id}")
        ->assertOk()
        ->json('data.0');

    expect($entry['actor']['label'])->toBe('Anna Smith')
        ->and($entry['acted_as'])->toBe(['id' => $this->customer->id, 'label' => 'Wanda Weber']);
});

it('tells the customer that staff did it', function (bool $isNamed, array $actor): void {
    app(AuditSettings::class)->fill(['reveal_staff_identity' => $isNamed])->save();

    signInAsCustomer();
    renameServer();

    expect(customerActivity())
        ->event->toBe('server.renamed')
        ->actor->toMatchArray($actor)
        ->actedAs->toBeNull()
        ->ip->toBeNull()
        ->userAgent->toBeNull();
})->with([
    'without a name' => [false, ['type' => 'staff', 'label' => 'Staff', 'id' => null]],
    'by name, when the panel shows them' => [true, ['type' => 'user', 'label' => 'Anna Smith']],
]);

it('leaves a link from a billing system alone', function (): void {
    $token = app(CreateApplicationTokenService::class)->handle($this->staff, 'Billing')->plainTextToken;
    $link = $this->withToken($token)
        ->postJson("/api/application/v1/users/{$this->customer->id}/generate-sso-token")
        ->assertCreated()
        ->json('data.link');

    Auth::shouldUse('web');
    $this->flushHeaders()->get($link)->assertRedirect(route('index'));
    renameServer();

    expect(AuditLog::query()->where('event', AuditEvent::SERVER_RENAMED)->sole())
        ->actor_id->toBe($this->customer->id)
        ->acted_as_id->toBeNull();
    $this->getJson('/api/client/v1/user')->assertJsonPath('data.is_staff_session', false);

    // Nothing to go back to: they stay signed in.
    $this->postJson('/api/auth/return-to-own-account')->assertNoContent();
    $this->assertAuthenticatedAs($this->customer);
});

describe('the way back', function (): void {
    it('leads to the account staff came from', function (): void {
        $this->customer->forceFill(['remember_token' => 'their-other-devices'])->save();
        signInAsCustomer();
        $this->getJson('/api/client/v1/user');
        $this->mock(ConsoleCloser::class)->shouldReceive('forSession')->once();

        $this->postJson('/api/auth/return-to-own-account')->assertNoContent();

        $this->assertAuthenticatedAs($this->staff);
        $this->getJson('/api/client/v1/user')->assertJsonPath('data.is_staff_session', false);
        $this->getJson('/api/admin/users')->assertOk();
        expect($this->customer->fresh()->remember_token)->toBe('their-other-devices');
    });

    it('leads past an account in between', function (): void {
        signInAsCustomer();
        $this->customer->forceFill(['admin_role_id' => $this->staff->admin_role_id])->save();
        auth()->forgetGuards();
        $other = User::factory()->create();

        $link = $this->postJson("/api/admin/users/{$other->id}/generate-sso-token")->assertCreated()->json('data.link');
        $this->get($link)->assertRedirect(route('index'));
        $this->assertAuthenticatedAs($other);
        $this->postJson('/api/auth/return-to-own-account')->assertNoContent();

        $this->assertAuthenticatedAs($this->staff);
    });

    it('leads nowhere from a browser staff were not signed in in', function (): void {
        $this->actingAs($this->staff);
        $link = signInLink();

        // Sent to the customer, or opened in a private window.
        auth()->forgetGuards();
        $this->flushSession();
        $this->get($link)->assertRedirect(route('index'));
        $this->postJson('/api/auth/return-to-own-account')->assertNoContent();

        $this->assertGuest();
    });

    it('is closed once something changed about the account', function (Closure $change): void {
        signInAsCustomer();
        $change($this->staff->fresh());

        $this->postJson('/api/auth/return-to-own-account')->assertNoContent();

        $this->assertGuest();
    })->with([
        'its password' => [fn (User $staff) => $staff->update(['password' => 'Another-Password-1'])],
        'its sessions were signed out' => [fn (User $staff) => app(SessionRevocationService::class)->revokeAllForUser($staff)],
        'it was suspended' => [fn (User $staff) => $staff->forceFill(['suspended_at' => now()])->save()],
    ]);
});

it('hides where staff are from the customer\'s sessions', function (): void {
    signInAsCustomer();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson('/api/client/v1/user')->assertOk();

    expect(SessionRecord::query()->where('user_id', $this->customer->id)->pluck('staff_id')->unique()->all())->toBe([$this->staff->id])
        // The customer wasn't there.
        ->and($this->customer->fresh()->last_active_at)->toBeNull();

    $this->getJson('/api/client/v1/account/sessions')
        ->assertJsonPath('data.0.is_staff', true)
        ->assertJsonPath('data.0.ip_address', null)
        ->assertJsonPath('data.0.user_agent', null);

    auth()->forgetGuards();
    $this->flushSession();
    $staffView = $this->actingAs($this->staff)->getJson("/api/admin/users/{$this->customer->id}/sessions")->assertOk()->json('data');
    expect(collect($staffView)->pluck('is_staff')->unique()->all())->toBe([true])
        ->and(collect($staffView)->pluck('ip_address')->filter()->all())->not->toBeEmpty();
});

it('ends with the staff member\'s own sessions and with their role', function (Closure $end): void {
    signInAsCustomer();
    $this->getJson('/api/client/v1/user')->assertOk();
    expect(SessionRecord::query()->where('staff_id', $this->staff->id)->exists())->toBeTrue();

    auth()->forgetGuards();
    $this->flushSession();
    $end($this->staff->fresh());

    expect(SessionRecord::query()->where('staff_id', $this->staff->id)->exists())->toBeFalse();
})->with([
    'signed out everywhere' => [fn (User $staff) => app(SessionRevocationService::class)->revokeAllForUser($staff)],
    'no longer staff' => [fn (User $staff) => test()->actingAs(admin())
        ->putJson("/api/admin/users/{$staff->id}", ['name' => $staff->name, 'email' => $staff->email, 'admin_role_id' => null])
        ->assertOk()],
]);
