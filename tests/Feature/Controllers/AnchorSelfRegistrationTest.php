<?php

use App\Data\Node\Testing\ConnectionResultData;
use App\Enums\Anchor\AnchorMode;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Models\AnchorEnrollmentKey;
use App\Models\AuditLog;
use App\Models\Node;
use App\Services\Anchor\AnchorEnrollmentKeyService;
use App\Services\Nodes\NodeConnectionTestService;
use Database\Factories\AnchorEnrollmentKeyFactory;
use Illuminate\Support\Facades\Cache;

const CLUSTER_CA = "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUQ29udm95IHRlc3QgY2x1c3RlciBDQTAKBggqhkjOPQQD\n-----END CERTIFICATE-----\n";

/*
 * `/api/anchor/enroll` is throttled to 10/minute per IP, and every request in
 * this file comes from the same test client address. The limiter lives in the
 * cache, which outlives the database rollback between tests, so without this a
 * later test fails on a limit an earlier one consumed.
 */
beforeEach(function () {
    Cache::flush();
    proxmoxAnswers(fn () => new ConnectionResultData(success: true));
});

/**
 * Mints a key without logging anyone in.
 *
 * Deliberately not through `actingAs(admin())` + the admin endpoint: that
 * session would still be authenticated when the "machine" posts to
 * `/api/anchor/enroll`, which is unauthenticated in production, and the issuing
 * admin would silently become the actor on the enrolling machine's audit rows.
 * The API path is covered end to end by its own test below.
 *
 * @param  list<string>  $tags
 */
function issueKey(?AnchorMode $mode = null, ?int $maxUses = 1, array $tags = []): string
{
    return app(AnchorEnrollmentKeyService::class)
        ->issue(name: 'Rack 4', mode: $mode, maxUses: $maxUses, tags: $tags)
        ->token;
}

/** What an agent sends about a Proxmox host, with the token it created there. */
function hostReport(array $overrides = []): array
{
    return array_replace([
        'hostname' => 'pve-07.example.com',
        'pve_node_name' => 'pve-07',
        'pve_version' => '9.2.2',
        'cpu' => ['sockets' => 2, 'cores' => 32, 'threads' => 64],
        'memory_bytes' => 549755813888,
        'version' => '0.2.0',
        'protocol' => ['min' => 1, 'max' => 1],
        'proxmox_token' => ['id' => 'root@pam!convoy-anchor-0a1b2c3d', 'secret' => '6f1c1f43-5d1e-4b7e-9d0a-1c2b3d4e5f60'],
        'proxmox_ca' => CLUSTER_CA,
    ], $overrides);
}

/**
 * Answers the panel's connection test with `$answer`, instead of a real
 * Proxmox host.
 *
 * @param  Closure(Node): ConnectionResultData  $answer
 */
function proxmoxAnswers(Closure $answer): void
{
    app()->instance(NodeConnectionTestService::class, new class($answer) extends NodeConnectionTestService
    {
        public function __construct(private Closure $answer) {}

        public function handle(Node $node): ConnectionResultData
        {
            return ($this->answer)($node);
        }
    });
}

function failed(ConnectionErrorCode $code): ConnectionResultData
{
    return new ConnectionResultData(success: false, errorMessage: "Failed: {$code->value}", errorCode: $code);
}

it('creates a node from what the host reports', function () {
    $token = issueKey();

    $response = $this->postJson('/api/anchor/enroll', [
        'token' => $token,
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    $node = Node::sole();

    expect($node->name)->toBe('pve-07')
        ->and($node->display_name)->toBe('pve-07.example.com')
        ->and($node->fqdn)->toBe('pve-07.example.com')
        ->and($node->port)->toBe(8006)
        ->and($node->should_verify_tls)->toBeTrue()
        // The system trust store was enough, so the cluster CA is not pinned.
        ->and($node->tls_ca)->toBeNull()
        ->and($node->token_id)->toBe('root@pam!convoy-anchor-0a1b2c3d')
        ->and($node->token_secret)->toBe('6f1c1f43-5d1e-4b7e-9d0a-1c2b3d4e5f60')
        ->and($node->socket_count)->toBe(2)
        ->and($node->core_count)->toBe(32)
        ->and($node->cpu_count)->toBe(64)
        ->and($node->memory)->toBe(549755813888)
        ->and($node->memory_overallocate)->toBe(0)
        ->and($node->tags)->toBe([])
        ->and($node->relay_id)->toBeNull()
        ->and($node->status)->toBe(NodeStatus::ONLINE)
        // No override: the agent is reached at the node's own address.
        ->and($node->agent_public_url)->toBeNull()
        ->and($node->anchorPublicUrl())->toBe('https://pve-07.example.com:2115')
        ->and($node->agent_version)->toBe('0.2.0')
        ->and($response->json('config.installation_id'))->toBe($node->agent_uuid)
        ->and($response->json('config.secret'))->toBe($node->agent_secret);

    // The key records that it was spent.
    $key = AnchorEnrollmentKey::sole();
    expect($node->agent_enrollment_key_id)->toBe($key->id)
        ->and($key->uses)->toBe(1)
        ->and($key->last_used_at)->not->toBeNull()
        ->and($key->isUsable())->toBeFalse();
});

it('gives the node the tags on its key', function () {
    $token = issueKey(tags: ['fra', 'nvme']);

    $this->postJson('/api/anchor/enroll', [
        'token' => $token,
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    expect(Node::sole()->tags)->toBe(['fra', 'nvme']);
});

it('verifies TLS with the cluster CA when the system trust store rejects the host', function () {
    proxmoxAnswers(fn (Node $node) => $node->tls_ca === null
        ? failed(ConnectionErrorCode::TLS_ERROR)
        : new ConnectionResultData(success: true));

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    $node = Node::sole();

    expect($node->should_verify_tls)->toBeTrue()
        ->and($node->tls_ca)->toBe(CLUSTER_CA)
        ->and($node->status)->toBe(NodeStatus::ONLINE);
});

it('falls back to the address the request came from', function () {
    proxmoxAnswers(fn (Node $node) => $node->fqdn === 'pve-07.example.com'
        ? failed(ConnectionErrorCode::DNS_ERROR)
        : new ConnectionResultData(success: true));

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    expect(Node::sole()->fqdn)->toBe('127.0.0.1');
});

it('creates the node as unreachable when the panel cannot reach its API', function () {
    proxmoxAnswers(fn () => failed(ConnectionErrorCode::TIMEOUT));

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    $node = Node::sole();

    // Kept, so the address can be fixed in node settings.
    expect($node->status)->toBe(NodeStatus::UNREACHABLE)
        ->and($node->status_code)->toBe(ConnectionErrorCode::TIMEOUT)
        ->and($node->fqdn)->toBe('pve-07.example.com')
        ->and($node->tls_ca)->toBe(CLUSTER_CA);
});

it('refuses a host that sent no API token, without spending the key', function () {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(['proxmox_token' => null]),
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Anchor did not send a Proxmox API token. Update Anchor on this host and run the command again.');

    expect(Node::count())->toBe(0)
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('refuses a host that did not report its Proxmox node name', function () {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(['pve_node_name' => null]),
    ])->assertUnprocessable();

    expect(Node::count())->toBe(0)
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('sends a relay to the Relays page instead of enrolling it with a key', function () {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'relay',
        'report' => ['hostname' => 'relay-1'],
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Add the relay under Relays in the panel and run the command shown there.');

    expect(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('never lets the report decide anything an admin decides', function () {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(tags: ['fra']),
        'mode' => 'agent',
        'report' => hostReport([
            'tags' => ['evil'],
            'memory_overallocate' => 500,
            'relay_id' => 99,
        ]),
    ])->assertOk();

    $node = Node::sole();

    expect($node->tags)->toBe(['fra'])
        ->and($node->memory_overallocate)->toBe(0)
        ->and($node->relay_id)->toBeNull()
        ->and($node->agent_reported_facts)->not->toHaveKeys(['tags', 'memory_overallocate', 'relay_id'])
        // The credential is stored as the credential, not as a fact.
        ->and($node->agent_reported_facts)->not->toHaveKeys(['proxmox_token', 'proxmox_ca'])
        ->and($node->agent_reported_facts['observed_source_ip'])->not->toBeNull();
});

it('refuses a key that cannot admit the mode presented', function () {
    $token = issueKey(mode: AnchorMode::RELAY);

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])
        ->assertUnprocessable();

    expect(Node::count())->toBe(0)
        // A refused attempt must not burn the key, or one wrong flag disposes
        // of a credential the operator then has to reissue.
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('refuses a revoked, expired or exhausted key without saying which', function () {
    foreach (['revoked', 'expired', 'exhausted'] as $state) {
        AnchorEnrollmentKey::factory()->{$state}()->create();
        $token = AnchorEnrollmentKeyFactory::$lastToken;

        $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])
            ->assertUnprocessable()
            // One message for every rejection: the presenter is
            // unauthenticated, and which it is tells them something they have
            // not earned the right to know.
            ->assertJsonPath('message', 'The enrollment key is invalid or expired.');
    }

    expect(Node::count())->toBe(0);
});

it('spends a single-use key exactly once', function () {
    $token = issueKey();

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])->assertOk();
    $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])->assertUnprocessable();

    expect(Node::count())->toBe(1)
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(1);
});

it('enrolls a whole rack from one reusable key', function () {
    $token = issueKey(maxUses: 3);

    foreach (['pve-01', 'pve-02', 'pve-03'] as $host) {
        $this->postJson('/api/anchor/enroll', [
            'token' => $token,
            'mode' => 'agent',
            'report' => hostReport(['hostname' => "{$host}.example.com", 'pve_node_name' => $host]),
        ])->assertOk();
    }

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])
        ->assertUnprocessable();

    expect(Node::orderBy('name')->pluck('name')->all())->toBe(['pve-01', 'pve-02', 'pve-03']);
});

it('lets the enroll page find the node a key created', function () {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    Node::factory()->create();
    $key = AnchorEnrollmentKey::sole();

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes?filter[agent_enrollment_key_id]={$key->id}")
        ->assertOk()
        ->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.name', 'pve-07');
});

it('re-keys an existing node and takes the new API token', function () {
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());
    $nodes = Node::count();

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    // Tokens are told apart by shape rather than by which lookup happens to
    // hit, so a mistyped rotation token is never evaluated as a new host.
    $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => hostReport()])
        ->assertOk()
        ->assertJsonPath('config.installation_id', $node->refresh()->agent_uuid);

    expect(Node::count())->toBe($nodes)
        ->and($node->token_id)->toBe('root@pam!convoy-anchor-0a1b2c3d')
        ->and($node->token_secret)->toBe('6f1c1f43-5d1e-4b7e-9d0a-1c2b3d4e5f60');
});

it('keeps the stored API token when a re-keying agent sends none', function () {
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());
    $before = [$node->token_id, $node->token_secret];

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    $this->postJson('/api/anchor/enroll', ['token' => $token])->assertOk();

    $node->refresh();
    expect([$node->token_id, $node->token_secret])->toBe($before);
});

it('stops mirroring the panel-side address into the agent config', function () {
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    // It describes how the panel reaches the agent, the agent never read it,
    // and mirroring it meant a correction needed a re-enrollment.
    $this->postJson('/api/anchor/enroll', ['token' => $token])
        ->assertOk()
        ->assertJsonMissingPath('config.public_url');
});

it('records that a host enrolled itself, and through which key', function () {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(tags: ['fra']),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    $log = AuditLog::query()->forEvent(AuditEvent::ADMIN_ANCHOR_SELF_ENROLLED)->sole();

    expect($log->properties['hostname'])->toBe('pve-07.example.com')
        ->and($log->properties['enrollment_key'])->toBe('Rack 4')
        ->and($log->properties['tags'])->toBe(['fra'])
        ->and($log->subject_id)->toBe(Node::sole()->id)
        // No actor: an enrolling host is not a panel principal, and casting it
        // as one would put a machine in the same column as the admins.
        ->and($log->actor)->toBeNull();
});

it('carries a key cut through the admin API, tags and all, to a new node', function () {
    // The seam between the two halves is the hash: the admin API stores it,
    // enrollment looks it up. Worth one test that crosses it for real.
    $token = $this->actingAs(admin())
        ->postJson('/api/admin/anchors/enrollment-keys', ['name' => 'Rack 4', 'tags' => ['FRA ', 'nvme']])
        ->assertCreated()
        ->assertJsonPath('data.tags', ['fra', 'nvme'])
        ->json('data.token');

    $this->postJson('/api/anchor/enroll', [
        'token' => $token,
        'mode' => 'agent',
        'report' => hostReport(['hostname' => 'pve-09', 'pve_node_name' => 'pve-09']),
    ])->assertOk();

    expect(Node::sole())
        ->name->toBe('pve-09')
        ->tags->toBe(['fra', 'nvme']);
});
