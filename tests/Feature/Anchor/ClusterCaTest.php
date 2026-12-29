<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\Node;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The agent reports its cluster CA's fingerprint with each heartbeat. A new CA
 * is taken when Proxmox confirms it over a connection the saved CA verifies,
 * and held for an admin otherwise.
 */

const OLD_CA_FINGERPRINT = 'E4:6A:4C:AE:DF:B1:AE:CD:8E:4C:64:93:A5:90:E7:73:D9:DF:62:5A:A6:28:A6:97:88:37:0F:09:FD:26:63:A5';
const NEW_CA_FINGERPRINT = '91:2B:21:49:06:6E:14:F7:71:A2:9B:A4:51:50:80:7C:D8:48:63:55:E6:1B:E6:38:DC:44:36:92:6F:4F:97:C2';

function clusterCa(string $which): string
{
    return file_get_contents(base_path("tests/Fixtures/Anchor/cluster-ca-{$which}.pem"));
}

function caAgent(array $attributes = []): Node
{
    return Node::factory()->withAgent()->create([
        'fqdn' => 'pve-01.example.com',
        'agent_public_url' => null,
        'agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY],
        'should_verify_tls' => true,
        'tls_ca' => clusterCa('old'),
        ...$attributes,
    ]);
}

function caHeartbeat(Node $node, array $body): TestResponse
{
    return test()->withToken($node->anchorUuid().'.'.$node->anchorSecret())
        ->postJson('/api/anchor/heartbeat', [
            'version' => '0.3.0',
            'mode' => 'agent',
            'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
            'capabilities' => $node->anchorCapabilities(),
            ...$body,
        ]);
}

/**
 * Proxmox's certificate listing, reporting `$fingerprint` for the cluster CA,
 * answered only to requests verified against the saved CA. Anything else
 * fails as an untrusted certificate would.
 */
function fakeCertificates(string $fingerprint, bool $savedCaVerifies = true): void
{
    Http::fake(function (Request $request, array $options) use ($fingerprint, $savedCaVerifies) {
        $verify = $options['verify'] ?? true;
        $withSavedCa = is_string($verify) && file_get_contents($verify) === clusterCa('old');

        if (! $savedCaVerifies || ! $withSavedCa || ! str_contains($request->url(), '/certificates/info')) {
            return Http::failedConnection('cURL error 60: SSL certificate problem: self-signed certificate in certificate chain')($request);
        }

        return Http::response(['data' => [
            ['filename' => 'pve-ssl.pem', 'fingerprint' => '00:11'],
            ['filename' => 'pve-root-ca.pem', 'fingerprint' => $fingerprint],
        ]]);
    });
}

it('changes nothing while the fingerprint matches', function (): void {
    Http::fake();
    $node = caAgent();

    caHeartbeat($node, ['proxmox_ca_fingerprint' => strtolower(OLD_CA_FINGERPRINT)])
        ->assertOk()
        ->assertJsonMissingPath('send_proxmox_ca');

    expect($node->refresh()->tls_ca)->toBe(clusterCa('old'))
        ->and($node->pending_tls_ca)->toBeNull();
    Http::assertNothingSent();
});

it('treats an agent that reports no fingerprint as unchanged', function (): void {
    Http::fake();
    $node = caAgent();

    caHeartbeat($node, [])->assertOk()->assertJsonMissingPath('send_proxmox_ca');

    expect($node->refresh()->tls_ca)->toBe(clusterCa('old'));
});

it('asks for the CA when the fingerprint changes', function (): void {
    Http::fake();
    $node = caAgent();

    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT])
        ->assertOk()
        ->assertJsonPath('send_proxmox_ca', true);

    // A CA that isn't the one fingerprinted is asked for again, not used.
    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT, 'proxmox_ca' => clusterCa('old')])
        ->assertJsonPath('send_proxmox_ca', true);

    expect($node->refresh()->tls_ca)->toBe(clusterCa('old'))
        ->and($node->pending_tls_ca)->toBeNull();
});

it('takes a new CA that Proxmox confirms over the saved CA', function (): void {
    fakeCertificates(NEW_CA_FINGERPRINT);
    // Off for the node itself: the check verifies anyway.
    $node = caAgent(['should_verify_tls' => false]);

    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT, 'proxmox_ca' => clusterCa('new')])
        ->assertOk()
        ->assertJsonMissingPath('send_proxmox_ca');

    expect($node->refresh()->tls_ca)->toBe(clusterCa('new'))
        ->and($node->pending_tls_ca)->toBeNull();

    $log = AuditLog::query()->where('event', AuditEvent::ADMIN_NODE_CLUSTER_CA_UPDATED)->sole();
    expect($log->actor_id)->toBeNull()
        ->and($log->properties)->toMatchArray([
            'previous_fingerprint' => OLD_CA_FINGERPRINT,
            'fingerprint' => NEW_CA_FINGERPRINT,
        ]);
});

it('holds a new CA it can\'t verify and keeps using the saved one', function (Closure $fake): void {
    $fake();
    $node = caAgent();

    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT, 'proxmox_ca' => clusterCa('new')])
        ->assertOk()
        ->assertJsonMissingPath('send_proxmox_ca');

    expect($node->refresh()->tls_ca)->toBe(clusterCa('old'))
        ->and($node->pending_tls_ca)->toBe(clusterCa('new'))
        ->and($node->pending_tls_ca_at)->not->toBeNull()
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_NODE_CLUSTER_CA_HELD)->count())->toBe(1);

    // Held once: the next heartbeats don't ask again or record it again.
    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT])->assertJsonMissingPath('send_proxmox_ca');
    expect(AuditLog::query()->where('event', AuditEvent::ADMIN_NODE_CLUSTER_CA_HELD)->count())->toBe(1);
})->with([
    'the saved CA no longer verifies' => [fn () => fakeCertificates(NEW_CA_FINGERPRINT, savedCaVerifies: false)],
    'Proxmox reports another CA' => [fn () => fakeCertificates(OLD_CA_FINGERPRINT)],
]);

it('holds a new CA for a node behind an agent address override', function (): void {
    fakeCertificates(NEW_CA_FINGERPRINT);
    $node = caAgent(['agent_public_url' => 'https://agent.example.net']);

    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT, 'proxmox_ca' => clusterCa('new')]);

    expect($node->refresh()->tls_ca)->toBe(clusterCa('old'))
        ->and($node->pending_tls_ca)->toBe(clusterCa('new'));
});

it('drops a held CA when the cluster goes back to the saved one', function (): void {
    Http::fake();
    $node = caAgent(['pending_tls_ca' => clusterCa('new'), 'pending_tls_ca_at' => now()]);

    caHeartbeat($node, ['proxmox_ca_fingerprint' => OLD_CA_FINGERPRINT])->assertOk();

    expect($node->refresh()->pending_tls_ca)->toBeNull();
});

it('leaves a node it verifies nothing on without a CA', function (): void {
    Http::fake();
    $node = caAgent(['tls_ca' => null, 'should_verify_tls' => false]);

    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT])->assertJsonMissingPath('send_proxmox_ca');

    expect($node->refresh()->tls_ca)->toBeNull();
});

it('gives a node known by a public certificate its cluster CA once Proxmox confirms it', function (bool $confirmed): void {
    // Saved without one when it was enrolled. It needs it when it serves its Proxmox certificate again.
    $node = caAgent(['tls_ca' => null]);
    Http::fake(['*' => Http::response(['data' => [[
        'filename' => 'pve-root-ca.pem',
        'fingerprint' => $confirmed ? NEW_CA_FINGERPRINT : OLD_CA_FINGERPRINT,
    ]]])]);

    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT])->assertJsonPath('send_proxmox_ca', true);
    caHeartbeat($node, ['proxmox_ca_fingerprint' => NEW_CA_FINGERPRINT, 'proxmox_ca' => clusterCa('new')])->assertOk();

    expect($node->refresh()->tls_ca)->toBe($confirmed ? clusterCa('new') : null)
        ->and($node->pending_tls_ca)->toBeNull();
})->with([true, false]);

it('lets an admin approve a held CA', function (): void {
    $node = caAgent(['pending_tls_ca' => clusterCa('new'), 'pending_tls_ca_at' => now()]);

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}")
        ->assertJsonPath('data.cluster_ca_fingerprint', OLD_CA_FINGERPRINT)
        ->assertJsonPath('data.pending_cluster_ca_fingerprint', NEW_CA_FINGERPRINT);

    $this->actingAs($admin = admin())
        ->postJson("/api/admin/nodes/{$node->id}/cluster-ca/approve")
        ->assertOk()
        ->assertJsonPath('data.cluster_ca_fingerprint', NEW_CA_FINGERPRINT)
        ->assertJsonPath('data.pending_cluster_ca_fingerprint', null);

    expect($node->refresh()->tls_ca)->toBe(clusterCa('new'))
        ->and($node->pending_tls_ca)->toBeNull()
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_NODE_CLUSTER_CA_APPROVED)->sole()->actor_id)->toBe($admin->id);
});

it('has nothing to approve without a held CA', function (): void {
    $node = caAgent();

    $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/cluster-ca/approve")
        ->assertConflict();
});

describe('re-enrollment', function (): void {
    beforeEach(function (): void {
        // Enrollment is throttled per IP, and the limiter outlives the rollback.
        Cache::flush();
    });

    function reenrollWithCa(Node $node, string $ca): TestResponse
    {
        $token = Str::random(48);
        $node->update([
            'agent_enrollment_token_hash' => hash('sha256', $token),
            'agent_enrollment_expires_at' => now()->addHour(),
        ]);

        return test()->postJson('/api/anchor/enroll', [
            'token' => $token,
            'mode' => 'agent',
            'report' => [
                'capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY, AnchorProtocol::ENROLL_REACHABILITY_CAPABILITY, AnchorProtocol::PANEL_IDENTITY_CAPABILITY],
                'proxmox_ca' => $ca,
            ],
        ]);
    }

    /** The agent's address check, passing with the system trust store or only with a CA. */
    function fakeAgentTrust(bool $systemStorePasses): void
    {
        Http::fake(function (Request $request, array $options) use ($systemStorePasses) {
            return is_string($options['verify'] ?? true) || $systemStorePasses
                ? Http::response(['status' => 'ok'])
                : Http::failedConnection('cURL error 60: SSL certificate problem: self-signed certificate in certificate chain')($request);
        });
    }

    it('gives a node without a CA the one its agent sent', function (): void {
        fakeAgentTrust(systemStorePasses: false);
        $node = caAgent(['tls_ca' => null, 'should_verify_tls' => false]);

        reenrollWithCa($node, clusterCa('new'))->assertOk();

        expect($node->refresh()->tls_ca)->toBe(clusterCa('new'));
    });

    it('gives a verified node without a CA the one its agent sent when only that verifies it', function (): void {
        fakeAgentTrust(systemStorePasses: false);
        $node = caAgent(['tls_ca' => null]);

        reenrollWithCa($node, clusterCa('new'))->assertOk();

        expect($node->refresh()->tls_ca)->toBe(clusterCa('new'));
    });

    it('keeps the CA of a node that serves a public certificate too', function (): void {
        fakeAgentTrust(systemStorePasses: true);
        $node = caAgent(['tls_ca' => null]);

        reenrollWithCa($node, clusterCa('new'))->assertOk();

        expect($node->refresh()->tls_ca)->toBe(clusterCa('new'));
    });

    it('replaces the saved CA and drops one that was held', function (): void {
        fakeAgentTrust(systemStorePasses: false);
        $node = caAgent(['pending_tls_ca' => clusterCa('new'), 'pending_tls_ca_at' => now()]);

        reenrollWithCa($node, clusterCa('new'))->assertOk();

        expect($node->refresh()->tls_ca)->toBe(clusterCa('new'))
            ->and($node->pending_tls_ca)->toBeNull();
    });
});
