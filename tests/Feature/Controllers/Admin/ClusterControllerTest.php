<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Cluster\ClusterFlagReason;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\User;

it('confirms a cluster by adopting the members it reports', function (): void {
    $cluster = Cluster::factory()->create([
        'member_names' => ['b'],
        'flagged_at' => now(),
        'flag_reason' => ClusterFlagReason::DISJOINT_MEMBERS,
        'flag_properties' => ['reported' => ['a'], 'recorded' => ['b']],
    ]);
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/clusters/{$cluster->id}/unflag")
        ->assertNoContent();

    // The next poll compares against the adopted members, so the flag stays down.
    expect($cluster->fresh())
        ->flagged_at->toBeNull()
        ->flag_reason->toBeNull()
        ->flag_properties->toBeNull()
        ->member_names->toBe(['a']);
    expect(AuditLog::query()->where('event', AuditEvent::ADMIN_CLUSTER_UNFLAGGED)->exists())->toBeTrue();
});

it('refuses a non-admin', function (): void {
    $cluster = Cluster::factory()->create(['flagged_at' => now()]);
    $user = User::factory()->create(['is_root_admin' => false]);

    $this->actingAs($user)
        ->postJson("/api/admin/clusters/{$cluster->id}/unflag")
        ->assertForbidden();

    expect($cluster->fresh()->flagged_at)->not->toBeNull();
});

it('gives the confirmed members a cluster of their own when others are recorded in the same row', function (): void {
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:AA',
        'member_names' => ['pve1'],
        'flagged_at' => now(),
        'flag_reason' => ClusterFlagReason::DISJOINT_MEMBERS,
        'flag_properties' => ['reported' => ['pve2'], 'reported_name' => 'second', 'recorded' => ['pve1']],
    ]);
    $first = Node::factory()->create(['name' => 'pve1', 'cluster_id' => $cluster->id]);
    $second = Node::factory()->create(['name' => 'pve2', 'cluster_id' => $cluster->id]);

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->postJson("/api/admin/clusters/{$cluster->id}/unflag")
        ->assertNoContent();

    expect($cluster->refresh())
        ->name->toBe('prod')
        ->member_names->toBe(['pve1'])
        ->flagged_at->toBeNull()
        ->and($first->refresh()->cluster_id)->toBe($cluster->id)
        ->and($second->refresh()->cluster)
        ->id->not->toBe($cluster->id)
        ->name->toBe('second')
        ->member_names->toBe(['pve2']);
});
