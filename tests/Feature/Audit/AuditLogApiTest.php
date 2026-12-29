<?php

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\AuditLog;
use App\Models\User;
use App\Settings\AuditSettings;

function recordFor($subject, AuditEvent $event, ?User $actor = null): AuditLog
{
    return Audit::record($event, subject: $subject, actor: $actor);
}

function revealStaffIdentity(bool $reveal): void
{
    $settings = app(AuditSettings::class);
    $settings->reveal_staff_identity = $reveal;
    $settings->save();
}

it('leaves nodes and storages out of what a customer sees', function (): void {
    [$user, , $server] = createServerModel();
    $record = fn (AuditEvent $event, array $properties) => Audit::record($event, subject: $server, properties: $properties);
    $record(AuditEvent::ADMIN_SERVER_CREATED, ['name' => 'web', 'node' => 'fra-1']);
    $record(AuditEvent::ADMIN_SERVER_DISK_CREATED, ['size' => 10, 'storage_id' => 4]);
    $record(AuditEvent::ADMIN_SERVER_DISK_MOVED, ['disk' => 'scsi1', 'from' => 'local-lvm', 'to' => 'ceph']);
    // Sizes, which the owner may know.
    $record(AuditEvent::ADMIN_SERVER_DISK_UPDATED, ['from' => 10, 'to' => 20]);

    $properties = fn (User $viewer) => collect($this->actingAs($viewer)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")->assertOk()->json('data'))
        ->pluck('properties', 'event')->all();

    expect($properties($user))->toEqual([
        'admin.server.created' => ['name' => 'web'],
        'admin.server.disk-created' => ['size' => 10],
        'admin.server.disk-moved' => ['disk' => 'scsi1'],
        'admin.server.disk-updated' => ['from' => 10, 'to' => 20],
    ])->and($properties(admin())['admin.server.disk-moved'])->toEqual(['disk' => 'scsi1', 'from' => 'local-lvm', 'to' => 'ceph']);
});

it('returns the audit feed for a server the caller owns', function (): void {
    [$user, , $server] = createServerModel();
    recordFor($server, AuditEvent::SERVER_POWER_SENT, $user);

    $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonPath('data.0.event', 'server.power.sent')
        ->assertJsonPath('data.0.actor.label', $user->name)
        ->assertJsonPath('data.0.actor.type', 'user');
});

it('hides admin-only events from the owner', function (): void {
    [$user, , $server] = createServerModel();
    recordFor($server, AuditEvent::SERVER_POWER_SENT, $user);
    recordFor($server, AuditEvent::ADMIN_USER_SSO_TOKEN_GENERATED, admin());

    $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'server.power.sent');
});

it('masks the admin who acted on a customer server by default', function (): void {
    [$user, , $server] = createServerModel();
    $staff = admin();
    $staff->forceFill(['name' => 'Alex Staffer'])->save();

    recordFor($server, AuditEvent::ADMIN_SERVER_SUSPENDED, $staff);

    $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        // The action is visible; the individual is not.
        ->assertJsonPath('data.0.event', 'admin.server.suspended')
        ->assertJsonPath('data.0.actor.type', 'staff')
        ->assertJsonPath('data.0.actor.label', 'Staff')
        ->assertJsonPath('data.0.actor.id', null);
});

it('keeps the admin masked after they lose their role or their account', function (): void {
    [$user, , $server] = createServerModel();
    $staff = admin();
    $staff->forceFill(['name' => 'Alex Staffer'])->save();

    recordFor($server, AuditEvent::ADMIN_SERVER_SUSPENDED, $staff);
    $feed = fn () => $this->actingAs($user)->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonPath('data.0.actor', ['type' => 'staff', 'label' => 'Staff', 'id' => null]);

    $staff->forceFill(['admin_role_id' => null])->save();
    $feed();

    $staff->delete();
    $feed();
});

it('names the admin once the operator turns identity reveal on', function (): void {
    [$user, , $server] = createServerModel();
    $staff = admin();
    $staff->forceFill(['name' => 'Alex Staffer'])->save();

    recordFor($server, AuditEvent::ADMIN_SERVER_SUSPENDED, $staff);
    revealStaffIdentity(true);

    $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonPath('data.0.actor.type', 'user')
        ->assertJsonPath('data.0.actor.label', 'Alex Staffer');
});

it('never masks anything from an admin viewer', function (): void {
    [, , $server] = createServerModel();
    $staff = admin();
    $staff->forceFill(['name' => 'Alex Staffer'])->save();

    recordFor($server, AuditEvent::ADMIN_SERVER_SUSPENDED, $staff);
    revealStaffIdentity(false);

    $this->actingAs(admin())
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonPath('data.0.actor.label', 'Alex Staffer');
});

it('shows a viewer their own address but not anyone else\'s', function (): void {
    [$user, , $server] = createServerModel();
    $other = User::factory()->create();

    $mine = recordFor($server, AuditEvent::SERVER_POWER_SENT, $user);
    $mine->forceFill(['ip' => '198.51.100.7'])->save();

    $theirs = recordFor($server, AuditEvent::SERVER_RENAMED, $other);
    $theirs->forceFill(['ip' => '198.51.100.8'])->save();

    $items = collect($this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        ->json('data'))
        ->keyBy('event');

    expect($items['server.power.sent']['ip'])->toBe('198.51.100.7')
        ->and($items['server.renamed']['ip'])->toBeNull();
});

it('keeps one server\'s feed out of another\'s', function (): void {
    [$user, , $server] = createServerModel();
    [, , $otherServer] = createServerModel();

    recordFor($server, AuditEvent::SERVER_POWER_SENT, $user);
    recordFor($otherServer, AuditEvent::SERVER_POWER_SENT, $user);

    $this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/audit-logs")
        ->assertSuccessful()
        ->assertJsonCount(1, 'data');
});

it('serves the panel-wide feed to admins, filterable by area', function (): void {
    [, $node, $server] = createServerModel();
    $staff = admin();

    recordFor($server, AuditEvent::SERVER_POWER_SENT, $staff);
    recordFor($node, AuditEvent::ADMIN_NODE_UPDATED, $staff);

    $this->actingAs($staff)
        ->getJson('/api/admin/audit-logs')
        ->assertSuccessful()
        ->assertJsonCount(2, 'data');

    $this->actingAs($staff)
        ->getJson('/api/admin/audit-logs?filter[area]=admin.node')
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'admin.node.updated')
        ->assertJsonPath('data.0.subject.type', 'node');
});

it('refuses the panel-wide feed to a non-admin', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/admin/audit-logs')
        ->assertForbidden();
});
