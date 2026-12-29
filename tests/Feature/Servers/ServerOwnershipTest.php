<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerPermission;
use App\Facades\Audit;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

/**
 * Handing a server to another account through the admin general-info endpoint.
 */
beforeEach(function (): void {
    fakeProxmox();
    Notification::fake();

    [$this->owner, , $this->server] = createServerModel();
    $this->newOwner = User::factory()->create();
    $this->endpoint = "/api/admin/servers/{$this->server->id}";
});

it('changes the owner and records it once', function (): void {
    $this->actingAs(admin())
        ->patchJson($this->endpoint, ['user_id' => $this->newOwner->id])
        ->assertSuccessful()
        ->assertJsonPath('data.user_id', $this->newOwner->id);

    $this->server->refresh();

    expect($this->server->user_id)->toBe($this->newOwner->id)
        ->and($this->server->owner_changed_at)->not->toBeNull()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_OWNER_CHANGED)->sole()->properties->all())
        ->toBe(['from' => $this->owner->email, 'to' => $this->newOwner->email])
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_UPDATED)->exists())->toBeFalse();
});

it('records the other fields apart from the owner', function (): void {
    $this->actingAs(admin())
        ->patchJson($this->endpoint, ['user_id' => $this->newOwner->id, 'name' => 'renamed'])
        ->assertSuccessful();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_UPDATED)->sole()->properties->all())
        ->toBe(['changed' => ['name']])
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_OWNER_CHANGED)->exists())->toBeTrue();
});

it('leaves the owner alone when the same account is sent', function (): void {
    $this->actingAs(admin())
        ->patchJson($this->endpoint, ['user_id' => $this->owner->id, 'name' => 'renamed'])
        ->assertSuccessful();

    expect($this->server->refresh()->owner_changed_at)->toBeNull()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_OWNER_CHANGED)->exists())->toBeFalse()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_UPDATED)->sole()->properties->all())
        ->toBe(['changed' => ['name']]);
});

it('drops the grant of a sub-user who becomes the owner', function (): void {
    subuser($this->server, [ServerPermission::POWER_START], $this->newOwner);
    subuser($this->server, [ServerPermission::POWER_START]);

    $this->actingAs(admin())
        ->patchJson($this->endpoint, ['user_id' => $this->newOwner->id])
        ->assertSuccessful();

    expect($this->server->subusers()->count())->toBe(0)
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_OWNER_CHANGED)->sole()->properties->get('subusers_revoked'))
        ->toBe(2);
});

it('shuts the previous owner out and lets the new one in', function (): void {
    $this->actingAs(admin())
        ->patchJson($this->endpoint, ['user_id' => $this->newOwner->id])
        ->assertSuccessful();

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertNotFound();

    $this->actingAs($this->newOwner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertSuccessful()
        ->assertJsonPath('data.is_owner', true);
});

it('starts the new owner\'s activity feed at the change', function (): void {
    Audit::record(AuditEvent::SERVER_POWER_SENT, subject: $this->server, actor: $this->owner);
    Audit::record(AuditEvent::SERVER_SUBUSER_ADDED, subject: $this->server, actor: $this->owner, properties: ['email' => 'friend@example.com']);

    $this->travel(1)->minutes();

    $this->actingAs(admin())
        ->patchJson($this->endpoint, ['user_id' => $this->newOwner->id])
        ->assertSuccessful();

    Audit::record(AuditEvent::SERVER_POWER_SENT, subject: $this->server->refresh(), actor: $this->newOwner);

    $this->actingAs($this->newOwner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.actor.label', $this->newOwner->name);

    // Staff still see the whole history, the owner change included.
    $this->actingAs(admin())
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonCount(4, 'data')
        ->assertJsonFragment(['event' => AuditEvent::ADMIN_SERVER_OWNER_CHANGED->value]);
});
