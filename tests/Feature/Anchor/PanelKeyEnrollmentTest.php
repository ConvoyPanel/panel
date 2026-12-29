<?php

use App\Enums\Anchor\PanelTlsMode;
use App\Models\AnchorEnrollmentKey;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\AnchorEnrollmentKeyService;
use App\Services\Anchor\AnchorSelfRegistrationService;
use App\Services\Anchor\PanelIdentity;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;

/*
 * Enrollment pins the panel's key (`--panel-key`), and every enroll and
 * heartbeat reply describes it in `panel_identity`.
 */

/** An agent's enrollment report from a build that checks the panel's key, or one that doesn't. */
function keyReport(bool $panelIdentity = true): array
{
    return [
        'hostname' => 'pve-07.example.com',
        'pve_node_name' => 'pve-07',
        'version' => '0.1.0-alpha.4',
        'protocol' => ['min' => 1, 'max' => 1],
        'capabilities' => [
            AnchorProtocol::PVE_PROXY_CAPABILITY,
            AnchorProtocol::ENROLL_REACHABILITY_CAPABILITY,
            ...($panelIdentity ? [AnchorProtocol::PANEL_IDENTITY_CAPABILITY] : []),
        ],
    ];
}

function enrolledNode(): Node
{
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());

    return $node->refresh();
}

/** @param  array<string, mixed>  $body */
function keyedHeartbeat(Node|Relay $installation, array $body = [], array $headers = []): TestResponse
{
    $json = json_encode([
        'version' => '0.1.0-alpha.4',
        'mode' => $installation->anchorMode()->value,
        'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
        'capabilities' => [AnchorProtocol::PANEL_IDENTITY_CAPABILITY],
        ...$body,
    ]);
    $config = Configuration::forSymmetricSigner(new Sha256, InMemory::plainText((string) $installation->anchorSecret()));
    $now = CarbonImmutable::now();
    $token = $config->builder()
        ->relatedTo((string) $installation->anchorUuid())
        ->permittedFor(AnchorProtocol::HEARTBEAT_AUDIENCE)
        ->identifiedBy(bin2hex(random_bytes(16)))
        ->issuedAt($now)
        ->canOnlyBeUsedAfter($now)
        ->expiresAt($now->addMinutes(2))
        ->withClaim('sha256', hash('sha256', $json))
        ->getToken($config->signer(), $config->signingKey())
        ->toString();

    return test()->call('POST', '/api/anchor/heartbeat', [], [], [], [
        'HTTP_AUTHORIZATION' => "Bearer {$token}",
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        ...collect($headers)->mapWithKeys(fn ($value, $name) => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $value])->all(),
    ], $json);
}

describe('enrollment commands', function (): void {
    it('pins the panel key in a node\'s command', function (): void {
        $node = enrolledNode();
        $fingerprint = app(PanelIdentity::class)->fingerprint();

        $data = $this->actingAs(admin())
            ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
            ->assertSuccessful()
            ->json('data');

        expect($data['command'])->toEndWith(" --panel-key {$fingerprint}")
            ->and($data['command'])->not->toContain('--panel-tls-sha256')
            ->and($data['panel_key'])->toBe($fingerprint)
            ->and($fingerprint)->toMatch('/^sha256:[0-9a-f]{64}$/');
    });

    it('pins it in a relay\'s command', function (): void {
        $relay = Relay::factory()->enrolled()->create();

        $command = $this->actingAs(admin())
            ->postJson("/api/admin/relays/{$relay->id}/enrollment")
            ->assertSuccessful()
            ->json('data.command');

        expect($command)->toEndWith(' --panel-key '.app(PanelIdentity::class)->fingerprint());
    });

    it('pins it in an enrollment key\'s command', function (): void {
        $command = $this->actingAs(admin())
            ->postJson('/api/admin/anchors/enrollment-keys', ['name' => 'Rack 4'])
            ->assertCreated()
            ->json('data.command');

        expect($command)->toEndWith(' --panel-key '.app(PanelIdentity::class)->fingerprint());
    });

    it('says to check the key when the panel\'s certificate is not from a CA', function (string $url, bool $selfServed, bool $check): void {
        config(['app.url' => $url, 'convoy.panel_identity.self_served' => $selfServed]);

        $this->actingAs(admin())
            ->postJson('/api/admin/nodes/'.enrolledNode()->id.'/agent/enrollment')
            ->assertJsonPath('data.check_panel_key', $check);

        $this->actingAs(admin())
            ->postJson('/api/admin/anchors/enrollment-keys', ['name' => 'Rack 4'])
            ->assertJsonPath('data.check_panel_key', $check);
    })->with([
        'a domain with a CA certificate' => ['https://panel.example.com', false, false],
        'an IP address' => ['https://203.0.113.5', true, true],
        'its own certificate on a domain' => ['https://panel.example.com', true, true],
        'plain HTTP' => ['http://panel.example.com', false, true],
    ]);
});

describe('the enrollment gate', function (): void {
    it('refuses a host whose Anchor does not check the panel key, without spending the key', function (): void {
        $token = app(AnchorEnrollmentKeyService::class)->issue(name: 'Rack 4')->token;

        $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => keyReport(false)])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Update Anchor on this host. This panel needs Anchor 0.1.0-alpha.4 or later.');

        expect(Node::count())->toBe(0)
            ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0);
    });

    it('refuses to re-key a node with it, and the command still works afterwards', function (): void {
        $node = enrolledNode();
        $secret = $node->agent_secret;
        $token = $this->actingAs(admin())->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")->json('data.token');

        $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => keyReport(false)])
            ->assertUnprocessable()
            ->assertJsonPath('message', AnchorSelfRegistrationService::OUTDATED_PANEL_IDENTITY);

        $node->refresh();
        expect($node->agent_secret)->toBe($secret)
            ->and($node->agent_enrollment_token_hash)->toBe(hash('sha256', $token));
    });

    it('gives a node upgraded from 5.x an installation id, and keeps it when it enrolls again', function (): void {
        Http::fake(['*' => Http::response(['status' => 'ok'])]);
        [, $node] = createServerModel();
        $node->update(Node::factory()->withoutAgent()->raw());

        $enroll = function () use ($node) {
            $token = $this->actingAs(admin())->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")->json('data.token');

            return $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => keyReport()])
                ->assertOk()
                ->json('config.installation_id');
        };

        $id = $enroll();

        expect($id)->toBeString()->and(Str::isUuid($id))->toBeTrue()
            ->and($node->refresh()->agent_uuid)->toBe($id)
            ->and($node->hasAnchor())->toBeTrue()
            ->and($enroll())->toBe($id);
    });

    it('refuses to re-key a relay with it', function (): void {
        $relay = Relay::factory()->enrolled()->create();
        $token = $this->actingAs(admin())->postJson("/api/admin/relays/{$relay->id}/enrollment")->json('data.token');

        $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => ['capabilities' => ['console.relay']]])
            ->assertUnprocessable()
            ->assertJsonPath('message', AnchorSelfRegistrationService::OUTDATED_PANEL_IDENTITY);

        expect($relay->refresh()->enrollment_token_hash)->toBe(hash('sha256', $token));
    });

    it('refuses the bundled relay with it', function (): void {
        config(['convoy.relay.token' => 'bundled-relay-token']);

        $this->postJson('/api/anchor/enroll', [
            'token' => 'bundled-relay-token',
            'mode' => 'relay',
            'report' => ['capabilities' => ['console.relay']],
        ])->assertUnprocessable()
            ->assertJsonPath('message', AnchorSelfRegistrationService::OUTDATED_PANEL_IDENTITY);

        expect(Relay::count())->toBe(0);
    });
});

describe('replies', function (): void {
    it('describes the key in the enroll reply, signed with the key Anchor pinned', function (): void {
        config(['convoy.relay.token' => 'bundled-relay-token']);
        $key = app(PanelIdentity::class)->current();
        $nonce = bin2hex(random_bytes(16));

        $response = $this->postJson('/api/anchor/enroll', [
            'token' => 'bundled-relay-token',
            'mode' => 'relay',
            'report' => ['capabilities' => ['console.relay', AnchorProtocol::PANEL_IDENTITY_CAPABILITY]],
        ], [
            AnchorProtocol::NONCE_HEADER => $nonce,
            AnchorProtocol::PANEL_KEY_HEADER => $key->keyId(),
        ])->assertOk();

        assertSignedBy($response, $key, $nonce);
        expect($response->json('panel_identity'))->toBe([
            'version' => 1,
            'key' => $key->describe(),
            'rotation' => null,
            'certificates' => [],
        ]);
    });

    it('records what a heartbeat says about the panel key and the connection', function (): void {
        $node = enrolledNode();
        $key = app(PanelIdentity::class)->current();
        $certificate = str_repeat('ef', 32);

        $response = keyedHeartbeat($node, [
            'panel_key' => $key->keyId(),
            'panel_tls' => ['mode' => 'pinned', 'certificate_sha256' => $certificate],
        ], [AnchorProtocol::PANEL_KEY_HEADER => $key->keyId()])->assertOk();

        assertSignedBy($response, $key);
        expect($response->json('panel_identity.key.id'))->toBe($key->keyId())
            ->and($response->json('config'))->not->toBeNull();

        $node->refresh();
        expect($node->agent_panel_key)->toBe($key->keyId())
            ->and($node->agent_panel_tls_mode)->toBe(PanelTlsMode::PINNED)
            ->and($node->agent_panel_certificate_sha256)->toBe($certificate);
    });

    it('records a relay\'s too', function (): void {
        $relay = Relay::factory()->enrolled()->create();
        $key = app(PanelIdentity::class)->current();

        keyedHeartbeat($relay, [
            'panel_key' => $key->keyId(),
            'panel_tls' => ['mode' => 'plain', 'certificate_sha256' => null],
        ])->assertOk();

        $relay->refresh();
        expect($relay->panel_key)->toBe($key->keyId())
            ->and($relay->panel_tls_mode)->toBe(PanelTlsMode::PLAIN)
            ->and($relay->panel_certificate_sha256)->toBeNull();
    });

    it('takes an Anchor that sends no key to have none pinned, and keeps the last connection report', function (array $body): void {
        $node = enrolledNode();
        $certificate = str_repeat('ab', 32);
        $node->update([
            'agent_panel_key' => '0123456789abcdef',
            'agent_panel_tls_mode' => PanelTlsMode::CA,
            'agent_panel_certificate_sha256' => $certificate,
        ]);

        keyedHeartbeat($node, $body)->assertOk();

        // Anchor leaves out panel_tls when it couldn't check the connection
        // before this heartbeat.
        $node->refresh();
        expect($node->agent_panel_key)->toBeNull()
            ->and($node->agent_panel_tls_mode)->toBe(PanelTlsMode::CA)
            ->and($node->agent_panel_certificate_sha256)->toBe($certificate);
    })->with([
        'an older Anchor, which sends neither' => [[]],
        'no key and no connection report' => [['panel_key' => null]],
        'a null connection report' => [['panel_key' => null, 'panel_tls' => null]],
    ]);

    it('keeps them through a liveness probe', function (): void {
        $node = enrolledNode();
        $node->update(['agent_panel_key' => '0123456789abcdef', 'agent_panel_tls_mode' => PanelTlsMode::CA]);

        $node->recordAnchorHeartbeat(['version' => '0.1.0', 'protocol_min' => 1, 'protocol_max' => 1, 'capabilities' => []]);

        expect($node->refresh()->agent_panel_key)->toBe('0123456789abcdef');
    });

    it('refuses a report it cannot read, signed', function (array $body): void {
        $nonce = bin2hex(random_bytes(16));

        $response = keyedHeartbeat(enrolledNode(), $body, [AnchorProtocol::NONCE_HEADER => $nonce])
            ->assertUnprocessable();

        assertSignedBy($response, app(PanelIdentity::class)->current(), $nonce);
    })->with([
        'a key id that is not one' => [['panel_key' => 'not-a-key-id']],
        'an unknown mode' => [['panel_tls' => ['mode' => 'trusting']]],
        'a certificate that is not a SHA-256' => [['panel_tls' => ['mode' => 'ca', 'certificate_sha256' => 'abc']]],
    ]);

    it('signs a reply for a key it does not hold with the primary key', function (): void {
        $node = enrolledNode();

        $response = keyedHeartbeat($node, ['panel_key' => '0123456789abcdef'], [
            AnchorProtocol::PANEL_KEY_HEADER => '0123456789abcdef',
        ])->assertOk();

        assertSignedBy($response, app(PanelIdentity::class)->primary());
    });
});
