<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Relay;
use App\Settings\AnchorSettings;

it('records only the fields a relay update changed', function (): void {
    $relay = Relay::factory()->create(['name' => 'Before']);

    $this->travel(5)->seconds();

    $this->actingAs(admin())
        ->putJson("/api/admin/relays/{$relay->id}", [
            'name' => 'After',
            'public_url' => $relay->public_url,
            'panel_url_override' => $relay->panel_url_override,
        ])
        ->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_RELAY_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

it('counts the nodes without a relay of their own for the default one, and keeps it while they use it', function (): void {
    [$default, $other] = Relay::factory()->count(2)->create();
    app(AnchorSettings::class)->fill(['default_relay_id' => $default->id])->save();
    Node::factory()->create(['relay_id' => $default->id]);
    Node::factory()->create(['relay_id' => $other->id]);
    $node = Node::factory()->create(['relay_id' => null]);
    // Without Anchor there is no console.
    Node::factory()->create(['relay_id' => null, 'agent_uuid' => null, 'agent_secret' => null]);

    $counts = collect($this->actingAs(admin())->getJson('/api/admin/relays')->assertOk()->json('data'))->pluck('nodes_count', 'id');
    expect($counts->all())->toEqual([$default->id => 2, $other->id => 1]);

    $default->nodes()->delete();
    $this->deleteJson("/api/admin/relays/{$default->id}")->assertConflict()->assertJsonPath('code', 'relay_in_use');

    $node->delete();
    $this->deleteJson("/api/admin/relays/{$default->id}")->assertNoContent();
});
