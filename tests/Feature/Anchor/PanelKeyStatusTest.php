<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Anchor\PanelTlsMode;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\PanelIdentity;
use App\Support\Anchor\PanelKey;
use Illuminate\Support\Facades\Cache;

/*
 * What the admin pages show about the panel key and how each node and relay
 * trusts the panel: the node page, the relay page, Needs attention and
 * Settings → Anchor.
 */

function keyedNode(array $attributes = []): Node
{
    return Node::factory()->withAgent()->create(['agent_enrolled_at' => now(), ...$attributes]);
}

it('shows a node\'s key and connection, and the pin command when it has no key', function (): void {
    $identity = app(PanelIdentity::class);
    $pinned = keyedNode(['agent_panel_key' => $identity->keyId(), 'agent_panel_tls_mode' => PanelTlsMode::PINNED]);
    $unpinned = keyedNode(['agent_panel_key' => null]);

    $this->actingAs(admin())->getJson("/api/admin/nodes/{$pinned->id}")
        ->assertJsonPath('data.agent_panel_key_status', 'pinned')
        ->assertJsonPath('data.agent_panel_tls_mode', 'pinned')
        ->assertJsonPath('data.agent_panel_key_command', null);

    $this->actingAs(admin())->getJson("/api/admin/nodes/{$unpinned->id}")
        ->assertJsonPath('data.agent_panel_key_status', 'none')
        ->assertJsonPath('data.agent_panel_key_command', "anchor pin-panel-key {$identity->fingerprint()}");
});

it('gives the pin command to a node on a key the panel no longer holds', function (): void {
    $node = keyedNode(['agent_panel_key' => '0123456789abcdef']);

    $this->actingAs(admin())->getJson("/api/admin/nodes/{$node->id}")
        ->assertJsonPath('data.agent_panel_key_status', 'retired')
        ->assertJsonPath('data.agent_panel_key_command', app(PanelIdentity::class)->pinCommand());
});

it('says nothing about the key of a node that has not enrolled', function (): void {
    $node = Node::factory()->withoutAgent()->create();

    $this->actingAs(admin())->getJson("/api/admin/nodes/{$node->id}")
        ->assertJsonPath('data.agent_panel_key_status', null)
        ->assertJsonPath('data.agent_panel_key_command', null);
});

it('shows a relay\'s, with the bundled relay\'s command run through convoy', function (): void {
    $relay = Relay::factory()->enrolled()->create(['panel_tls_mode' => PanelTlsMode::OFF]);
    $bundled = Relay::factory()->enrolled()->create(['bundled' => true, 'panel_tls_mode' => PanelTlsMode::PLAIN]);
    $command = app(PanelIdentity::class)->pinCommand();

    $relays = collect($this->actingAs(admin())->getJson('/api/admin/relays')->assertOk()->json('data'))->keyBy('id');

    expect($relays[$relay->id]['panel_tls_mode'])->toBe('off')
        ->and($relays[$relay->id]['panel_key_status'])->toBe('none')
        ->and($relays[$relay->id]['panel_key_command'])->toBe($command)
        ->and($relays[$bundled->id]['panel_key_command'])->toBe("convoy shell relay {$command}");
});

it('puts every node\'s and relay\'s connection in the overview', function (): void {
    Cache::flush();
    $node = keyedNode(['agent_panel_tls_mode' => PanelTlsMode::PINNED, 'agent_panel_key' => app(PanelIdentity::class)->keyId()]);
    $relay = Relay::factory()->enrolled()->create(['panel_tls_mode' => PanelTlsMode::OFF]);

    $response = $this->actingAs(admin())->getJson('/api/admin/overview')->assertOk();

    expect(collect($response->json('data.nodes'))->firstWhere('id', $node->id))
        ->toMatchArray(['panel_tls_mode' => 'pinned', 'panel_key_status' => 'pinned'])
        ->and($response->json('data.relays'))->toBe([[
            'id' => $relay->id,
            'name' => $relay->name,
            'bundled' => false,
            'panel_tls_mode' => 'off',
            'panel_key_status' => 'none',
        ]]);
});

it('shows Settings → Anchor the key and which installations are on it', function (): void {
    $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/Anchor/identity-vectors.json')), true);
    $directory = panelKeys($vectors['keys']['old']['seed_hex'], $vectors['keys']['new']['seed_hex']);
    touch("{$directory}/identity.next.key", 1766059200);
    $old = new PanelKey(hex2bin($vectors['keys']['old']['seed_hex']));
    $new = new PanelKey(hex2bin($vectors['keys']['new']['seed_hex']));

    $moved = keyedNode(['display_name' => 'pve-1', 'agent_panel_key' => $new->keyId()]);
    $waiting = keyedNode(['display_name' => 'pve-2', 'agent_panel_key' => $old->keyId()]);
    $relay = Relay::factory()->enrolled()->create(['name' => 'Edge relay', 'panel_tls_mode' => PanelTlsMode::PINNED]);
    Node::factory()->withoutAgent()->create();

    $data = $this->actingAs(admin())->getJson('/api/admin/anchors/panel-key')->assertOk()->json('data');

    expect($data['fingerprint'])->toBe($new->fingerprint())
        ->and($data['pin_command'])->toBe("anchor pin-panel-key {$new->fingerprint()}")
        ->and($data['previous_fingerprint'])->toBe($old->fingerprint())
        ->and($data['rotation_started_at'])->toStartWith('2025-12-18T12:00:00')
        ->and($data['installations'])->toBe([
            ['mode' => 'agent', 'id' => $moved->id, 'name' => 'pve-1', 'key_status' => 'pinned', 'tls_mode' => null],
            ['mode' => 'agent', 'id' => $waiting->id, 'name' => 'pve-2', 'key_status' => 'previous', 'tls_mode' => null],
            ['mode' => 'relay', 'id' => $relay->id, 'name' => 'Edge relay', 'key_status' => 'none', 'tls_mode' => 'pinned'],
        ]);
});

it('lets an admin who can read Anchor settings see it', function (): void {
    $this->actingAs(operator([AdminPermission::ANCHORS_READ]))->getJson('/api/admin/anchors/panel-key')->assertOk();
    $this->actingAs(operator([AdminPermission::NODES_READ]))->getJson('/api/admin/anchors/panel-key')->assertForbidden();
});
