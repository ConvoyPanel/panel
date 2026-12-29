<?php

use App\Data\Server\ConsoleSessionData;
use App\Enums\Server\ConsoleType;
use App\Exceptions\Http\RefusedException;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\AnchorSessionService;
use App\Services\Anchor\GuestNetworkSettings;
use App\Services\Api\JWTService;
use App\Services\Proxmox\ProxmoxClient;
use App\Settings\AnchorSettings;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The node's agent is reached at the node's own address, the panel hands every
 * installation its settings in the heartbeat reply, and a relay ships with the
 * panel. These cover each of those from the outside: what goes over the wire
 * to an installation, and what an admin sees and edits.
 */

beforeEach(function (): void {
    // Enrollment is throttled per IP, and the limiter outlives the rollback.
    Cache::flush();
});

function networkingCa(): string
{
    return "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUbmV0d29ya2luZyB0ZXN0IENBMAoGCCqGSM49BAMC\n-----END CERTIFICATE-----\n";
}

/** An enrolled agent at its derived address, able to take settings from the panel. */
function remoteConfigAgent(array $attributes = [], array $capabilities = [AnchorProtocol::REMOTE_CONFIG_CAPABILITY]): Node
{
    return Node::factory()->withAgent()->create([
        'fqdn' => 'pve-01.example.com',
        'agent_public_url' => null,
        'agent_capabilities' => ['console.qemu.vnc', 'console.qemu.terminal', AnchorProtocol::PVE_PROXY_CAPABILITY, ...$capabilities],
        ...$attributes,
    ]);
}

/** @param  Node|Relay  $installation */
function heartbeat($installation, array $body = []): TestResponse
{
    return test()->withToken($installation->anchorUuid().'.'.$installation->anchorSecret())
        ->postJson('/api/anchor/heartbeat', [
            'version' => '0.3.0',
            'mode' => $installation->anchorMode()->value,
            'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
            'capabilities' => $installation->anchorCapabilities(),
            ...$body,
        ]);
}

function relayClaim(string $token, Relay $relay): array
{
    return app(JWTService::class)->decode($relay->anchorSecret(), $token)->claims()->get('relay');
}

describe('agent address', function (): void {
    it('is the node address on the agent port', function (): void {
        expect(remoteConfigAgent()->anchorPublicUrl())->toBe('https://pve-01.example.com:2115');
    });

    it('brackets an IPv6 node address', function (): void {
        expect(remoteConfigAgent(['fqdn' => '2001:db8::7'])->anchorPublicUrl())->toBe('https://[2001:db8::7]:2115');
    });

    it('uses the override when one is set', function (): void {
        $node = remoteConfigAgent(['agent_public_url' => 'https://agent.example.net']);

        expect($node->anchorPublicUrl())->toBe('https://agent.example.net')
            ->and($node->agentUrlIsDerived())->toBeFalse();
    });

    it('has none when the node has no agent', function (): void {
        expect(Node::factory()->withoutAgent()->create()->anchorPublicUrl())->toBeNull();
    });
});

describe('TLS to the node', function (): void {
    it('checks the chain against the cluster CA without the hostname', function (): void {
        $node = Node::factory()->create(['should_verify_tls' => true, 'tls_ca' => networkingCa()]);

        $options = ProxmoxClient::tlsOptions($node);

        expect($options['verify'])->toBeString()->toEndWith('.pem')
            ->and($options['curl'][CURLOPT_SSL_VERIFYHOST])->toBe(0);
    });

    it('keeps the hostname check for a public certificate', function (): void {
        $node = Node::factory()->create(['should_verify_tls' => true, 'tls_ca' => null]);

        expect(ProxmoxClient::tlsOptions($node))->toBe(['verify' => true]);
    });

    it('hands relays and migration destinations the cluster CA when the panel does not verify the node', function (): void {
        $node = remoteConfigAgent(['tls_ca' => networkingCa(), 'should_verify_tls' => false]);

        expect(ProxmoxClient::tlsOptions($node))->toBe(['verify' => false])
            ->and($node->agentTrustedCa())->toBe(networkingCa());
    });

    it('verifies an overridden agent address the ordinary way', function (): void {
        $node = remoteConfigAgent(['tls_ca' => networkingCa(), 'agent_public_url' => 'https://agent.example.net']);

        expect($node->anchorHttpOptions())->toBe([])
            ->and($node->agentTrustedCa())->toBeNull();
    });
});

describe('heartbeat reply', function (): void {
    it('tells an agent at its own address to serve TLS on every interface', function (): void {
        $node = remoteConfigAgent();

        $config = heartbeat($node)->assertOk()->json('config');

        expect($config)->toMatchArray([
            'revision' => $node->anchorSettingsRevision(),
            'listen_addr' => '0.0.0.0:2115',
            'tls' => 'proxmox',
        ])->and($config['panel_url'])->toEndWith('/');
    });

    it('sends an older agent only the panel URL', function (): void {
        $node = remoteConfigAgent(capabilities: []);

        expect(heartbeat($node)->assertOk()->json('config'))
            ->toHaveKeys(['revision', 'panel_url'])
            ->not->toHaveKeys(['listen_addr', 'tls']);
    });

    it('leaves an agent behind an override listening where it is', function (): void {
        $node = remoteConfigAgent(['agent_public_url' => 'https://agent.example.net']);

        expect(heartbeat($node)->assertOk()->json('config'))->not->toHaveKeys(['listen_addr', 'tls']);
    });

    it('sends the node its own panel URL override', function (): void {
        $node = remoteConfigAgent(['agent_panel_url_override' => 'https://panel.internal']);

        expect(heartbeat($node)->json('config.panel_url'))->toBe('https://panel.internal/');
    });

    it('changes the revision when a setting changes', function (): void {
        $node = remoteConfigAgent();
        $before = heartbeat($node)->json('config.revision');

        $node->update(['agent_panel_url_override' => 'https://panel.internal']);

        expect(heartbeat($node)->json('config.revision'))->not->toBe($before);
    });

    it('records the revision the agent applied', function (): void {
        $node = remoteConfigAgent(capabilities: [AnchorProtocol::REMOTE_CONFIG_CAPABILITY, AnchorProtocol::TLS_CAPABILITY]);

        heartbeat($node, ['config' => ['revision' => $node->anchorSettingsRevision()]])->assertOk();

        expect($node->refresh()->anchorSettingsApplied())->toBeTrue()
            ->and($node->anchorConfigError())->toBeNull();
    });

    it('sends the settings again to an agent whose config file was edited by hand', function (): void {
        $node = remoteConfigAgent(['agent_capabilities' => [AnchorProtocol::REMOTE_CONFIG_CAPABILITY]]);
        $applied = $node->anchorSettingsRevision();

        // It has the revision, and serves plain HTTP all the same.
        $offered = heartbeat($node, ['config' => ['revision' => $applied]])->assertOk()->json('config.revision');

        expect($offered)->not->toBe($applied)
            ->and($node->refresh()->anchorSettingsApplied())->toBeFalse();

        // Still no HTTPS after it applied them: asked again in an hour, not every minute.
        expect(heartbeat($node, ['config' => ['revision' => $offered]])->json('config.revision'))->toBe($offered);

        $this->travel(61)->minutes();
        expect(heartbeat($node, ['config' => ['revision' => $offered]])->json('config.revision'))->not->toBe($offered);
    });

    it('records settings the agent refused', function (): void {
        $node = remoteConfigAgent();

        heartbeat($node, ['config' => [
            'revision' => 'aaaaaaaaaaaaaaaa',
            'error' => ['revision' => $node->anchorSettingsRevision(), 'message' => 'address already in use'],
        ]])->assertOk();

        $node->refresh();

        expect($node->anchorSettingsApplied())->toBeFalse()
            ->and($node->anchorConfigError())->toBe([
                'revision' => $node->anchorSettingsRevision(),
                'message' => 'address already in use',
            ]);
    });

    it('keeps the recorded revision when a heartbeat has no config', function (): void {
        $node = remoteConfigAgent(['agent_config_revision' => 'bbbbbbbbbbbbbbbb']);

        heartbeat($node)->assertOk();

        expect($node->refresh()->agent_config_revision)->toBe('bbbbbbbbbbbbbbbb');
    });

    it('cannot say whether an agent without remote settings is current', function (): void {
        expect(remoteConfigAgent(capabilities: [])->anchorSettingsApplied())->toBeNull();
    });
});

describe('re-enrollment', function (): void {
    /** Puts a rotation token on the node, as the admin enrollment endpoint does. */
    function rotationToken(Node $node): string
    {
        $token = Str::random(48);
        $node->update([
            'agent_enrollment_token_hash' => hash('sha256', $token),
            'agent_enrollment_expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    it('writes TLS on every interface for an agent that can take it', function (): void {
        Http::fake(['*' => Http::response(['status' => 'ok'])]);
        $node = remoteConfigAgent(capabilities: []);

        $config = $this->postJson('/api/anchor/enroll', [
            'token' => rotationToken($node),
            'mode' => 'agent',
            'report' => ['capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY, AnchorProtocol::ENROLL_REACHABILITY_CAPABILITY, AnchorProtocol::PANEL_IDENTITY_CAPABILITY, AnchorProtocol::REMOTE_CONFIG_CAPABILITY, AnchorProtocol::TLS_CAPABILITY]],
        ])->assertOk()->json('config');

        expect($config)->toMatchArray([
            'listen_addr' => '0.0.0.0:2115',
            'tls' => 'proxmox',
            'revision' => $node->refresh()->anchorSettingsRevision(),
        ])->and($node->anchorCan(AnchorProtocol::TLS_CAPABILITY))->toBeTrue();
    });

    it('keeps an older agent on loopback without TLS', function (): void {
        Http::fake(['*' => Http::response(['status' => 'ok'])]);
        $node = remoteConfigAgent(capabilities: []);

        $config = $this->postJson('/api/anchor/enroll', [
            'token' => rotationToken($node),
            'mode' => 'agent',
            'report' => ['capabilities' => ['console.qemu.vnc', AnchorProtocol::PVE_PROXY_CAPABILITY, AnchorProtocol::ENROLL_REACHABILITY_CAPABILITY, AnchorProtocol::PANEL_IDENTITY_CAPABILITY]],
        ])->assertOk()->json('config');

        expect($config)->toMatchArray(['listen_addr' => '127.0.0.1:2115', 'tls' => 'off']);
    });
});

describe('bundled relay', function (): void {
    beforeEach(function (): void {
        config([
            'convoy.relay.token' => 'bundled-relay-token',
            'convoy.relay.panel_url' => 'http://web:8081',
            'app.url' => 'https://panel.example.com',
        ]);
    });

    function enrollBundled(string $mode = 'relay'): TestResponse
    {
        return test()->postJson('/api/anchor/enroll', [
            'token' => 'bundled-relay-token',
            'mode' => $mode,
            'report' => [
                'version' => '0.3.0',
                'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
                'capabilities' => ['console.relay', AnchorProtocol::RELAY_CA_CAPABILITY, AnchorProtocol::PANEL_IDENTITY_CAPABILITY],
            ],
        ]);
    }

    it('enrolls with the token from the panel environment', function (): void {
        $config = enrollBundled()->assertOk()->json('config');

        $relay = Relay::where('bundled', true)->sole();

        expect($config)->toMatchArray([
            'mode' => 'relay',
            'listen_addr' => '0.0.0.0:2115',
            'tls' => 'off',
            'installation_id' => $relay->uuid,
            'secret' => $relay->secret,
            'panel_url' => 'http://web:8081/',
        ])
            ->and($relay->anchorPublicUrl())->toBe('https://panel.example.com/relay')
            ->and($relay->anchorCan(AnchorProtocol::RELAY_CA_CAPABILITY))->toBeTrue();
    });

    it('becomes the default relay when none is set', function (): void {
        enrollBundled()->assertOk();

        expect(app(AnchorSettings::class)->defaultRelay()?->bundled)->toBeTrue();
    });

    it('leaves a default an admin chose', function (): void {
        $chosen = Relay::factory()->enrolled()->create();
        $settings = app(AnchorSettings::class);
        $settings->default_relay_id = $chosen->id;
        $settings->save();

        enrollBundled()->assertOk();

        expect(app(AnchorSettings::class)->default_relay_id)->toBe($chosen->id);
    });

    it('reuses its row and rotates the secret on every enrollment', function (): void {
        $first = enrollBundled()->json('config.secret');
        $second = enrollBundled()->json('config.secret');

        expect(Relay::where('bundled', true)->count())->toBe(1)
            ->and($second)->not->toBe($first);
    });

    it('refuses the token for an agent', function (): void {
        enrollBundled('agent')->assertUnprocessable();

        expect(Relay::count())->toBe(0);
    });

    it('refuses the token on the public site', function (string $port): void {
        $this->withServerVariables(['CONVOY_LISTENER_PORT' => $port]);

        enrollBundled()->assertUnprocessable();
        expect(Relay::count())->toBe(0);

        $this->withServerVariables(['CONVOY_LISTENER_PORT' => '8081']);
        enrollBundled()->assertOk();
    })->with(['8080', '8443']);

    it('takes the token anywhere once the relay is pointed at another address', function (): void {
        config(['convoy.relay.panel_url' => 'https://panel.example.com']);
        $this->withServerVariables(['CONVOY_LISTENER_PORT' => '8443']);

        enrollBundled()->assertOk();
    });

    it('is not a way in when no token is configured', function (): void {
        config(['convoy.relay.token' => null]);

        enrollBundled()->assertUnprocessable();
    });

    it('follows the panel address', function (): void {
        enrollBundled()->assertOk();
        config(['app.url' => 'https://new.example.com/']);

        expect(Relay::where('bundled', true)->sole()->anchorPublicUrl())->toBe('https://new.example.com/relay');
    });

    it('cannot be deleted from the panel', function (): void {
        enrollBundled()->assertOk();
        $relay = Relay::where('bundled', true)->sole();

        $this->actingAs(admin())->deleteJson("/api/admin/relays/{$relay->id}")->assertConflict();

        expect($relay->fresh())->not->toBeNull();
    });

    it('takes only a new name', function (): void {
        enrollBundled()->assertOk();
        $relay = Relay::where('bundled', true)->sole();

        $this->actingAs(admin())->putJson("/api/admin/relays/{$relay->id}", [
            'name' => 'Panel relay',
            'public_url' => 'https://elsewhere.example.com',
        ])->assertOk();

        expect($relay->refresh()->name)->toBe('Panel relay')
            ->and($relay->public_url)->toBeNull();
    });
});

describe('console sessions', function (): void {
    function consoleFor(Node $node): ConsoleSessionData
    {
        [, , $server] = createServerModel();
        $server->update(['node_id' => $node->id]);
        Http::fake(['*/config' => Http::response(serverConfigFixture())]);

        return app(AnchorSessionService::class)->create($server->refresh(), admin(), ConsoleType::NOVNC);
    }

    it('goes through the default relay and hands it the cluster CA', function (): void {
        $node = remoteConfigAgent(['tls_ca' => networkingCa()], [AnchorProtocol::REMOTE_CONFIG_CAPABILITY, AnchorProtocol::TLS_CAPABILITY]);
        $relay = Relay::factory()->enrolled()->create([
            'capabilities' => ['console.relay', AnchorProtocol::RELAY_CA_CAPABILITY],
        ]);
        $settings = app(AnchorSettings::class);
        $settings->default_relay_id = $relay->id;
        $settings->save();

        $session = consoleFor($node);

        expect($session->url)->toStartWith(str_replace('https://', 'wss://', $relay->public_url))
            ->and(relayClaim($session->token, $relay))->toMatchArray([
                'url' => 'wss://pve-01.example.com:2115/api/v1/console',
                'ca' => networkingCa(),
            ]);
    });

    it('prefers the node relay over the default', function (): void {
        $node = remoteConfigAgent();
        $own = Relay::factory()->enrolled()->create();
        $default = Relay::factory()->enrolled()->create();
        $node->update(['relay_id' => $own->id]);
        $settings = app(AnchorSettings::class);
        $settings->default_relay_id = $default->id;
        $settings->save();

        expect(app(AnchorSessionService::class)->relayFor($node->refresh())->id)->toBe($own->id);
    });

    it('refuses a relay too old to check the node certificate', function (): void {
        $node = remoteConfigAgent(['tls_ca' => networkingCa()], [AnchorProtocol::REMOTE_CONFIG_CAPABILITY, AnchorProtocol::TLS_CAPABILITY]);
        $relay = Relay::factory()->enrolled()->create(['name' => 'Old relay']);
        $node->update(['relay_id' => $relay->id]);

        expect(fn () => consoleFor($node->refresh()))
            ->toThrow(RefusedException::class, 'Relay Old relay is too old');
    });
});

describe('connectivity card', function (): void {
    it('describes each path for a node with an agent', function (): void {
        Http::fake(['pve-01.example.com:2115/api/v1/info' => Http::response(['mode' => 'agent'])]);
        $node = remoteConfigAgent(['agent_config_revision' => null]);
        $node->update(['agent_config_revision' => $node->anchorSettingsRevision()]);

        $rows = collect($this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}/connectivity")
            ->assertOk()
            ->json('data.rows'))->keyBy('path');

        expect($rows->keys()->all())->toBe(['agent_to_panel', 'panel_to_agent', 'console'])
            ->and($rows['agent_to_panel']['state'])->toBe('ok')
            ->and($rows['panel_to_agent'])->toMatchArray([
                'state' => 'ok',
                'address' => 'https://pve-01.example.com:2115',
                'overridden' => false,
            ])
            // No relay, and the agent serves the Proxmox certificate.
            ->and($rows['console']['state'])->toBe('failed');
    });

    it('goes by the certificate at the node’s own address for a console without a relay', function (bool $isPublic, string $state): void {
        Cache::flush();
        $node = remoteConfigAgent(['tls_ca' => 'CA', 'agent_public_url' => 'https://pve-01.example.com:2443']);
        Http::fake(fn ($request, array $options) => $isPublic || is_string($options['verify'] ?? true)
            ? Http::response(['mode' => 'agent'])
            : Http::failedConnection('cURL error 60: SSL certificate problem: unable to get local issuer certificate')($request));

        $rows = collect($this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}/connectivity")
            ->json('data.rows'))->keyBy('path');

        expect($rows['panel_to_agent']['state'])->toBe('ok')
            ->and($rows['console']['state'])->toBe($state);
    })->with([
        'a public one' => [true, 'ok'],
        'the cluster’s, which no browser trusts' => [false, 'failed'],
    ]);

    it('says when a proxy keeps browsers from opening a console', function (int $status, string $state): void {
        Http::fake([
            'pve-01.example.com:2115/*' => Http::response(['mode' => 'agent']),
            'relay.example.com/api/v1/console' => Http::response(status: $status),
        ]);
        $node = remoteConfigAgent();
        $relay = Relay::factory()->enrolled()->create([
            'public_url' => 'https://relay.example.com',
            'last_seen_at' => now(),
        ]);
        $node->update(['relay_id' => $relay->id]);

        $row = collect($this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}/connectivity")
            ->json('data.rows'))->firstWhere('path', 'console');

        expect($row['state'])->toBe($state);
        $state === 'ok'
            ? expect($row['detail'])->toBeNull()
            : expect($row['detail'])->toBe('The proxy in front of https://relay.example.com blocks WebSockets, so no console opens.');
        Http::assertSent(fn ($request) => $request->hasHeader('Upgrade', 'websocket'));
    })->with([
        'the upgrade arrives, without a session' => [401, 'ok'],
        'a plain request arrives' => [400, 'failed'],
        'something else answers the panel' => [502, 'ok'],
    ]);

    it('says when something other than the agent answers', function (): void {
        Http::fake(['pve-01.example.com:2115/api/v1/info' => Http::response('<html>', 200)]);
        $node = remoteConfigAgent([], [AnchorProtocol::REMOTE_CONFIG_CAPABILITY, AnchorProtocol::TLS_CAPABILITY]);

        $row = collect($this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}/connectivity")
            ->json('data.rows'))->firstWhere('path', 'panel_to_agent');

        expect($row['state'])->toBe('failed')
            ->and($row['detail'])->toBe('There’s no Anchor agent at this address.');
    });

    it('shows refused settings on the agent-to-panel row', function (): void {
        Http::fake(['*' => Http::response(['mode' => 'agent'])]);
        $node = remoteConfigAgent();
        $node->update(['agent_config_error' => [
            'revision' => $node->anchorSettingsRevision(),
            'message' => 'address already in use',
        ]]);

        $row = collect($this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}/connectivity")
            ->json('data.rows'))->firstWhere('path', 'agent_to_panel');

        expect($row['state'])->toBe('failed')
            ->and($row['detail'])->toContain('address already in use');
    });

    it('marks the path to the agent unverified when its certificate is not checked', function (): void {
        Http::fake(['*' => Http::response(['mode' => 'agent'])]);
        $node = remoteConfigAgent(['should_verify_tls' => false], [AnchorProtocol::TLS_CAPABILITY]);

        $row = collect($this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}/connectivity")
            ->json('data.rows'))->firstWhere('path', 'panel_to_agent');

        expect($row['unverified'])->toBeTrue()
            ->and($row['detail'])->toBe('The certificate isn’t verified.');
    });

    it('turns the agent paths off for a node without one', function (): void {
        $node = Node::factory()->withoutAgent()->create();

        $data = $this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}/connectivity")
            ->assertOk()
            ->json('data');

        expect($data['has_agent'])->toBeFalse()
            ->and(collect($data['rows'])->where('state', 'off')->pluck('path')->all())
            ->toBe(['agent_to_panel', 'panel_to_agent', 'console']);
    });

    it('sets and clears the overrides', function (): void {
        Http::fake(['*' => Http::response(['mode' => 'agent'])]);
        $node = remoteConfigAgent();
        $relay = Relay::factory()->enrolled()->create();

        $this->actingAs(admin())->patchJson("/api/admin/nodes/{$node->id}/connectivity", [
            'agent_public_url' => 'https://agent.example.net',
            'agent_panel_url_override' => 'https://panel.internal',
            'relay_id' => $relay->id,
        ])->assertOk()->assertJsonPath('data.agent_public_url', 'https://agent.example.net');

        expect($node->refresh())
            ->agent_public_url->toBe('https://agent.example.net')
            ->agent_panel_url_override->toBe('https://panel.internal')
            ->relay_id->toBe($relay->id);

        $this->actingAs(admin())->patchJson("/api/admin/nodes/{$node->id}/connectivity", [
            'agent_public_url' => '',
            'relay_id' => null,
        ])->assertOk();

        expect($node->refresh())
            ->agent_public_url->toBeNull()
            ->agent_panel_url_override->toBe('https://panel.internal')
            ->relay_id->toBeNull();
    });

    it('rejects an address that is not a URL', function (): void {
        $node = remoteConfigAgent();

        $this->actingAs(admin())->patchJson("/api/admin/nodes/{$node->id}/connectivity", [
            'agent_public_url' => 'pve-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('agent_public_url');
    });
});

describe('default relay setting', function (): void {
    it('is set and cleared from the Anchor settings', function (): void {
        $relay = Relay::factory()->enrolled()->create();

        $this->actingAs(admin())
            ->putJson('/api/admin/settings/anchor', ['default_relay_id' => $relay->id])
            ->assertOk();

        expect(app(AnchorSettings::class)->default_relay_id)->toBe($relay->id);

        $this->actingAs(admin())
            ->putJson('/api/admin/settings/anchor', ['default_relay_id' => null])
            ->assertOk();

        expect(app(AnchorSettings::class)->default_relay_id)->toBeNull();
    });

    it('does not touch the panel URL when only the relay changes', function (): void {
        $settings = app(AnchorSettings::class);
        $settings->panel_url = 'https://panel.internal';
        $settings->save();

        $this->actingAs(admin())
            ->putJson('/api/admin/settings/anchor', ['default_relay_id' => null])
            ->assertOk();

        expect(app(AnchorSettings::class)->panel_url)->toBe('https://panel.internal');
    });
});

describe('keeping guests off the node', function (): void {
    it('sends nothing unless a bridge is blocked and the agent can do it', function (): void {
        $able = remoteConfigAgent(capabilities: [GuestNetworkSettings::CAPABILITY]);
        $old = remoteConfigAgent();
        NetworkInterface::create(['node_id' => $able->id, 'name' => 'vmbr1']);
        NetworkInterface::create(['node_id' => $old->id, 'name' => 'vmbr1', 'is_node_blocked' => true]);

        expect(heartbeat($able)->assertOk()->json())->not->toHaveKey('guest_networks')
            ->and(heartbeat($old)->assertOk()->json())->not->toHaveKey('guest_networks');
    });

    it('sends the blocked bridges, and lifts them once none is left', function (): void {
        $node = remoteConfigAgent(capabilities: [GuestNetworkSettings::CAPABILITY]);
        NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
        $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr1', 'is_node_blocked' => true]);

        $sent = heartbeat($node)->assertOk()->json('guest_networks');
        expect($sent['networks'])->toBe([['bridge' => 'vmbr1', 'block_node' => true, 'block_tailscale' => true, 'allow' => []]])
            ->and($sent['resolver'])->toBe('1.1.1.1')
            ->and($sent['zone_firewall_bridges'])->toBeFalse();

        $interface->update(['is_node_blocked' => false]);
        $report = [
            'revision' => $sent['revision'],
            'refused' => [['bridge' => 'vmbr1', 'reason' => 'the node\'s default route goes through it']],
            'allowed' => [],
            'error' => null,
        ];

        $lifted = heartbeat($node, ['guest_networks' => $report])->assertOk()->json('guest_networks');
        expect($lifted['networks'])->toBe([])
            ->and($lifted['revision'])->not->toBe($sent['revision'])
            ->and($node->refresh()->agent_guest_networks)->toEqual($report);

        // A new install knows of none, so there is nothing to lift.
        expect(heartbeat($node)->assertOk()->json())->not->toHaveKey('guest_networks')
            ->and($node->refresh()->agent_guest_networks)->toBeNull();
    });

    it('names the way in on each VLAN, who keeps it, and a nameserver the node doesn\'t have itself', function (): void {
        $node = remoteConfigAgent(capabilities: [GuestNetworkSettings::CAPABILITY]);
        $node->update(['nameservers' => ['10.21.0.1', '9.9.9.9'], 'network_addresses' => ['10.21.0.1']]);
        NetworkInterface::create([
            'node_id' => $node->id,
            'name' => 'vmbr1',
            'is_node_blocked' => true,
            'node_interfaces' => ['vmbr1', 'vmbr1.10'],
            'node_access_allowed' => ['10.21.0.15'],
        ]);

        $sent = heartbeat($node)->assertOk()->json('guest_networks');

        expect($sent['resolver'])->toBe('9.9.9.9')
            // The node routes for a bridge the admin made.
            ->and($sent['zone_firewall_bridges'])->toBeTrue()
            ->and(array_column($sent['networks'], 'allow', 'bridge'))
            ->toBe(['vmbr1' => ['10.21.0.15'], 'vmbr1.10' => ['10.21.0.15']]);
    });

    it('fixes the NAT rule of a bridge the admin made, whether it is blocked or not', function (): void {
        $node = remoteConfigAgent(capabilities: [GuestNetworkSettings::CAPABILITY]);
        NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr1', 'node_interfaces' => ['vmbr1']]);

        expect(heartbeat($node)->assertOk()->json('guest_networks'))
            ->toMatchArray(['zone_firewall_bridges' => true, 'networks' => []])
            ->not->toHaveKey('resolver');
    });

    it('keeps separated servers from reaching each other by way of the node', function (): void {
        $isolates = remoteConfigAgent(capabilities: [GuestNetworkSettings::CAPABILITY, GuestNetworkSettings::ISOLATION_CAPABILITY]);
        $older = remoteConfigAgent(capabilities: [GuestNetworkSettings::CAPABILITY]);
        foreach ([$isolates, $older] as $node) {
            NetworkInterface::create(['node_id' => $node->id, 'name' => 'open', 'sdn_zone' => 'open', 'is_node_blocked' => true]);
            NetworkInterface::create([
                'node_id' => $node->id, 'name' => 'apart', 'sdn_zone' => 'apart', 'is_isolated' => true, 'node_access_allowed' => ['10.50.0.9'],
            ]);
        }

        // Only what has to be blocked needs a nameserver, or an address that keeps its way in.
        $apart = ['bridge' => 'apart', 'block_node' => false, 'block_tailscale' => false, 'allow' => [], 'isolate_guests' => true];
        $open = ['bridge' => 'open', 'block_node' => true, 'block_tailscale' => true, 'allow' => []];

        expect(heartbeat($isolates)->assertOk()->json('guest_networks.networks'))->toBe([$apart, [...$open, 'isolate_guests' => false]])
            ->and(heartbeat($older)->assertOk()->json('guest_networks.networks'))->toBe([$open]);

        $isolates->networkInterfaces()->where('name', 'open')->delete();
        expect(heartbeat($isolates)->json('guest_networks'))
            ->toMatchArray(['networks' => [$apart]])
            ->not->toHaveKey('resolver');
    });

    it('blocks other tunnels where it blocks the tailnet', function (): void {
        $node = remoteConfigAgent(capabilities: [GuestNetworkSettings::CAPABILITY, GuestNetworkSettings::TUNNELS_CAPABILITY]);
        NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr1', 'is_node_blocked' => true]);

        expect(heartbeat($node)->assertOk()->json('guest_networks.networks.0'))
            ->toBe(['bridge' => 'vmbr1', 'block_node' => true, 'block_tailscale' => true, 'allow' => [], 'block_tunnels' => true]);
    });

    it('keeps what Anchor says about ways into the tailnet', function (): void {
        $node = remoteConfigAgent();
        $exposed = [['bridge' => 'vmbr1', 'rule' => '-A POSTROUTING -s 10.21.0.0/24 -j MASQUERADE']];

        heartbeat($node, ['tailnet_exposed' => $exposed])->assertOk();
        expect($node->refresh()->agent_tailnet_exposed)->toEqual($exposed);

        // An Anchor that can't tell.
        heartbeat($node)->assertOk();
        expect($node->refresh()->agent_tailnet_exposed)->toBeNull();
    });
});
