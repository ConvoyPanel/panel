<?php

use App\Data\Node\Testing\ConnectionResultData;
use App\Enums\Anchor\AnchorMode;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Models\AnchorEnrollmentKey;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\AgentAddressCheckService;
use App\Services\Anchor\AnchorEnrollmentKeyService;
use App\Services\Anchor\AnchorEnrollmentService;
use App\Services\Anchor\AnchorSelfRegistrationService;
use App\Services\Nodes\NodeConnectionTestService;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Database\Factories\AnchorEnrollmentKeyFactory;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;

const CLUSTER_CA = "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUQ29udm95IHRlc3QgY2x1c3RlciBDQTAKBggqhkjOPQQD\n-----END CERTIFICATE-----\n";

/*
 * `/api/anchor/enroll` is throttled to 10/minute per IP, and every request in
 * this file comes from the same test client address. The limiter lives in the
 * cache, which outlives the database rollback between tests, so without this a
 * later test fails on a limit an earlier one consumed.
 */
beforeEach(function (): void {
    Cache::flush();
    // Enrolling never calls the node's Proxmox API, only the agent's /health.
    proxmoxAnswers(fn () => throw new LogicException('Nothing should call the node here.'));
    fakeAgent();
    // What most hosts look like: a hostname nothing resolves, and the agent at
    // the address the request came from, with Proxmox's certificate.
    agentAnswers(fn (string $host, bool|string $verify) => match (true) {
        $host === 'pve-07.example.com' => 'dns',
        $verify === true => 'tls',
        default => 'ok',
    });
});

/**
 * Answers the panel's address check from now on. `$answer` gets the host tried
 * and Guzzle's `verify` option (true for the system trust store, a CA file path
 * otherwise), and says `ok`, `dns`, `tls`, `timeout` or `refused`.
 *
 * Every try is kept in `$GLOBALS['agentTries']` as [host, whether the CA was
 * used], and its timeouts in `$GLOBALS['agentTimeouts']`. The fake itself is
 * registered once, in beforeEach, because the first fake registered answers.
 *
 * @param  Closure(string, bool|string): string  $answer
 */
function agentAnswers(Closure $answer): void
{
    $GLOBALS['agentAnswer'] = $answer;
    $GLOBALS['agentTries'] = [];
    $GLOBALS['agentTimeouts'] = [];
}

function fakeAgent(): void
{
    Http::fake(function (Request $request, array $options): PromiseInterface {
        $host = trim((string) parse_url($request->url(), PHP_URL_HOST), '[]');
        $verify = $options['verify'] ?? true;
        $GLOBALS['agentTries'][] = [$host, is_string($verify)];
        $GLOBALS['agentTimeouts'][] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

        $failure = match (($GLOBALS['agentAnswer'])($host, $verify)) {
            'ok' => null,
            'dns' => "cURL error 6: Could not resolve host: {$host}",
            'tls' => 'cURL error 35: SSL certificate problem: self-signed certificate in certificate chain',
            'timeout' => 'cURL error 28: Connection timed out after 3001 milliseconds',
            'refused' => "cURL error 7: Failed to connect to {$host} port 2115: Connection refused",
        };

        return $failure === null
            ? Http::response(['status' => 'ok'])
            : Http::failedConnection($failure)($request);
    });
}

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

/** What an agent sends about a Proxmox host. */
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
        'capabilities' => [
            'console.qemu.vnc',
            'console.qemu.terminal',
            AnchorProtocol::PVE_PROXY_CAPABILITY,
            AnchorProtocol::ENROLL_REACHABILITY_CAPABILITY,
            AnchorProtocol::PANEL_IDENTITY_CAPABILITY,
        ],
        'proxmox_ca' => CLUSTER_CA,
    ], $overrides);
}

/**
 * Answers the panel's connection test with `$answer`, instead of an agent in
 * front of a real Proxmox host.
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

it('creates a node from what the host reports', function (): void {
    $token = issueKey();

    $response = $this->postJson('/api/anchor/enroll', [
        'token' => $token,
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    $node = Node::sole();

    expect($node->name)->toBe('pve-07')
        ->and($node->display_name)->toBe('pve-07.example.com')
        // The hostname didn't resolve, so the address the request came from.
        ->and($node->fqdn)->toBe('127.0.0.1')
        ->and($node->should_verify_tls)->toBeTrue()
        ->and($node->tls_ca)->toBe(CLUSTER_CA)
        ->and($node->socket_count)->toBe(2)
        ->and($node->core_count)->toBe(32)
        ->and($node->cpu_count)->toBe(64)
        ->and($node->memory)->toBe(549755813888)
        ->and($node->memory_overallocate)->toBe(0)
        ->and($node->tags)->toBe([])
        ->and($node->relay_id)->toBeNull()
        ->and($node->status)->toBe(NodeStatus::UNKNOWN)
        ->and($node->agent_capabilities)->toContain(AnchorProtocol::PVE_PROXY_CAPABILITY)
        // No override: the agent is reached at the node's own address.
        ->and($node->agent_public_url)->toBeNull()
        ->and($node->anchorPublicUrl())->toBe('https://127.0.0.1:2115')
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

it('gives the node the tags on its key', function (): void {
    $token = issueKey(tags: ['fra', 'nvme']);

    $this->postJson('/api/anchor/enroll', [
        'token' => $token,
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    expect(Node::sole()->tags)->toBe(['fra', 'nvme']);
});

it('tells anchor enroll which address reached the node, and why the others did not', function (): void {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk()
        ->assertJsonPath('name', 'pve-07.example.com')
        ->assertJsonPath('reachability', [
            'address' => '127.0.0.1',
            'attempts' => [
                ['address' => 'pve-07.example.com', 'error' => "didn't resolve"],
                ['address' => '127.0.0.1', 'error' => null],
            ],
            'hint' => null,
        ]);

    // A DNS failure says nothing about the certificate, so the CA is tried
    // only where the system trust store refused it.
    expect($GLOBALS['agentTries'])->toBe([
        ['pve-07.example.com', false],
        ['127.0.0.1', false],
        ['127.0.0.1', true],
    ]);
});

it('keeps the hostname when it answers with a public certificate', function (): void {
    agentAnswers(fn () => 'ok');

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk()->assertJsonPath('reachability.address', 'pve-07.example.com');

    $node = Node::sole();
    expect($node->fqdn)->toBe('pve-07.example.com')
        // Kept for the day the node serves its Proxmox certificate again.
        ->and($node->tls_ca)->toBe(CLUSTER_CA)
        ->and($node->status)->toBe(NodeStatus::UNKNOWN);
});

it('tries the name with a domain before the hostname', function (): void {
    agentAnswers(fn (string $host) => $host === 'pve-07.fra.example.com' ? 'ok' : 'dns');

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(['hostname' => 'pve-07', 'fqdn' => 'pve-07.fra.example.com']),
    ])->assertOk()->assertJsonPath('reachability.address', 'pve-07.fra.example.com');

    expect($GLOBALS['agentTries'])->toBe([['pve-07.fra.example.com', false]])
        ->and(Node::sole()->fqdn)->toBe('pve-07.fra.example.com')
        ->and(Node::sole()->display_name)->toBe('pve-07');
});

it('verifies TLS with the cluster CA when the system trust store rejects the host', function (): void {
    agentAnswers(fn (string $host, bool|string $verify) => $verify === true ? 'tls' : 'ok');

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    $node = Node::sole();
    expect($node->fqdn)->toBe('pve-07.example.com')
        ->and($node->tls_ca)->toBe(CLUSTER_CA)
        ->and($GLOBALS['agentTries'])->toBe([['pve-07.example.com', false], ['pve-07.example.com', true]]);
});

it('enrolls a node no address reached, at the address the request came from, as unreachable', function (): void {
    agentAnswers(fn (string $host) => $host === '127.0.0.1' ? 'timeout' : 'dns');

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk()
        ->assertJsonPath('reachability.address', null)
        ->assertJsonPath('reachability.attempts', [
            ['address' => 'pve-07.example.com', 'error' => "didn't resolve"],
            ['address' => '127.0.0.1', 'error' => "didn't answer on port 2115"],
        ])
        ->assertJsonPath('reachability.hint', "Allow port 2115 from Convoy to this node. If Convoy reaches this node over a VPN such as Tailscale, set Address on the node's Settings page in Convoy to its VPN address. Use the IP address if Convoy's host can't resolve the VPN name.");

    $node = Node::sole();
    // Never the hostname, which nothing resolved. The status poll keeps
    // trying this address, and it can be changed on the node's page.
    expect($node->fqdn)->toBe('127.0.0.1')
        ->and($node->tls_ca)->toBe(CLUSTER_CA)
        ->and($node->status)->toBe(NodeStatus::UNREACHABLE)
        ->and($node->status_code)->toBe(ConnectionErrorCode::TIMEOUT)
        ->and($node->status_message)->toBe("Convoy couldn't reach the agent: pve-07.example.com didn't resolve; 127.0.0.1 didn't answer on port 2115.")
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(1);
});

it('says to check the certificate when no address took it', function (): void {
    agentAnswers(fn () => 'tls');

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk()
        ->assertJsonPath('reachability.attempts.1', [
            'address' => '127.0.0.1',
            'error' => "served a certificate Convoy doesn't trust",
        ])
        ->assertJsonPath('reachability.hint', "Check the certificate Proxmox serves on port 8006, or set Address on the node's Settings page in Convoy to another of its addresses.");
});

it('gives each try of the address check a few seconds at most', function (): void {
    agentAnswers(fn () => 'ok');

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(),
    ])->assertOk();

    expect($GLOBALS['agentTimeouts'])->toBe([[AgentAddressCheckService::TIMEOUT_SECONDS, AgentAddressCheckService::TIMEOUT_SECONDS]]);
});

it('refuses an Anchor that cannot answer the address check, without spending the key', function (): void {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(['capabilities' => ['console.qemu.vnc', AnchorProtocol::PVE_PROXY_CAPABILITY]]),
    ])->assertUnprocessable()
        ->assertJsonPath('message', AnchorSelfRegistrationService::UNCHECKED_AGENT);

    expect(Node::count())->toBe(0)
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0)
        ->and($GLOBALS['agentTries'])->toBe([]);
});

it('refuses an Anchor that cannot carry the Proxmox API calls, without spending the key', function (): void {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(['capabilities' => ['console.qemu.vnc']]),
    ])->assertUnprocessable()
        ->assertJsonPath('message', AnchorSelfRegistrationService::OUTDATED_AGENT);

    expect(Node::count())->toBe(0)
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('refuses a host that did not report its Proxmox node name', function (): void {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(['pve_node_name' => null]),
    ])->assertUnprocessable();

    expect(Node::count())->toBe(0)
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('sends a relay to the Relays page instead of enrolling it with a key', function (): void {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'relay',
        'report' => ['hostname' => 'relay-1'],
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Add the relay under Relays in the panel and run the command shown there.');

    expect(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('never lets the report decide anything an admin decides', function (): void {
    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(tags: ['fra']),
        'mode' => 'agent',
        'report' => hostReport([
            'tags' => ['evil'],
            'memory_overallocate' => 500,
            'relay_id' => 99,
            // What an older build sent. A secret is never kept as a fact.
            'proxmox_token' => ['id' => 'root@pam!convoy-anchor-0a1b2c3d', 'secret' => '6f1c1f43-5d1e-4b7e-9d0a-1c2b3d4e5f60'],
        ]),
    ])->assertOk();

    $node = Node::sole();

    expect($node->tags)->toBe(['fra'])
        ->and($node->memory_overallocate)->toBe(0)
        ->and($node->relay_id)->toBeNull()
        ->and($node->agent_reported_facts)->not->toHaveKeys(['tags', 'memory_overallocate', 'relay_id'])
        ->and($node->agent_reported_facts)->not->toHaveKeys(['proxmox_token', 'proxmox_ca'])
        ->and($node->agent_reported_facts['observed_source_ip'])->not->toBeNull();
});

it('refuses a key that cannot admit the mode presented', function (): void {
    $token = issueKey(mode: AnchorMode::RELAY);

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])
        ->assertUnprocessable();

    expect(Node::count())->toBe(0)
        // A refused attempt must not burn the key, or one wrong flag disposes
        // of a credential the operator then has to reissue.
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0);
});

it('refuses a revoked, expired or exhausted key without saying which', function (): void {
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

it('gives the reason in JSON to an Anchor that does not ask for it', function (): void {
    // As versions up to alpha.6 post it. A page came back, so all they could print was the status.
    $this->call('POST', '/api/anchor/enroll', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => '*/*',
        'HTTP_USER_AGENT' => 'anchor',
    ], content: json_encode(['token' => 'mistyped', 'mode' => 'agent', 'report' => hostReport()]))
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('message', 'The enrollment token is invalid or expired.');
});

it('spends a single-use key exactly once', function (): void {
    $token = issueKey();

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])->assertOk();
    $this->postJson('/api/anchor/enroll', ['token' => $token, 'mode' => 'agent', 'report' => hostReport()])->assertUnprocessable();

    expect(Node::count())->toBe(1)
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(1);
});

it('enrolls a whole rack from one reusable key', function (): void {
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

/** A cluster CA the panel can read, unlike CLUSTER_CA. */
function readableCa(): string
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'Proxmox Virtual Environment'], $key), null, $key, 30), $pem);

    return $pem;
}

it('refuses a host that is a node already, without spending the key', function (array $node, array $report): void {
    $existing = Node::factory()->withAgent()->create([
        'name' => 'pve-07',
        'display_name' => 'us-west',
        'fqdn' => '192.0.2.44',
        ...$node,
    ]);
    $secret = $existing->agent_secret;

    $this->postJson('/api/anchor/enroll', ['token' => issueKey(), 'mode' => 'agent', 'report' => hostReport($report)])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This host is already us-west in Convoy. Open its Settings and use Install and enroll Anchor.');

    expect(Node::sole()->agent_secret)->toBe($secret)
        ->and($existing->refresh()->agent_pending_secret)->toBeNull()
        ->and(AnchorEnrollmentKey::sole()->uses)->toBe(0)
        ->and($GLOBALS['agentTries'])->toBe([]);
})->with([
    'at the address it reports' => [['fqdn' => 'PVE-07.example.com'], []],
    'at the address it calls from, and before Anchor' => [['fqdn' => '127.0.0.1', 'agent_uuid' => null, 'agent_secret' => null, 'agent_enrolled_at' => null], []],
    'with the same cluster CA' => function () {
        $ca = readableCa();

        return [['tls_ca' => $ca], ['proxmox_ca' => $ca]];
    },
]);

it('takes a host that only shares its Proxmox name or its CA with a node', function (array $node): void {
    $ca = readableCa();
    Node::factory()->withAgent()->create(['fqdn' => '192.0.2.44', ...$node, 'tls_ca' => ($node['tls_ca'] ?? null) === 'same' ? $ca : readableCa()]);

    $this->postJson('/api/anchor/enroll', [
        'token' => issueKey(),
        'mode' => 'agent',
        'report' => hostReport(['proxmox_ca' => $ca]),
    ])->assertOk();

    expect(Node::count())->toBe(2);
})->with([
    'the name every fresh install suggests' => [['name' => 'pve-07']],
    'another member of its cluster' => [['name' => 'pve-08', 'tls_ca' => 'same']],
]);

it('lets the enroll page find the node a key created', function (): void {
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
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'pve-07');
});

it('re-keys an existing node', function (): void {
    [, $node] = createServerModel();
    // At its own address: the factory gives an agent an override.
    $node->update([...Node::factory()->withAgent()->raw(), 'agent_public_url' => null]);
    $nodes = Node::count();
    $secret = $node->agent_secret;

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    // Tokens are told apart by shape rather than by which lookup happens to
    // hit, so a mistyped rotation token is never evaluated as a new host.
    agentAnswers(fn () => 'ok');
    $fqdn = $node->fqdn;

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => hostReport()])
        ->assertOk()
        ->assertJsonPath('config.installation_id', $node->refresh()->agent_uuid)
        // Checked at the address the node has, and only reported: an admin
        // chose it.
        ->assertJsonPath('reachability.address', $fqdn);

    expect(Node::count())->toBe($nodes)
        ->and($node->fqdn)->toBe($fqdn)
        ->and($node->agent_pending_secret)->not->toBeIn([null, $secret])
        ->and($node->agent_capabilities)->toContain(AnchorProtocol::PVE_PROXY_CAPABILITY)
        ->and($GLOBALS['agentTries'])->toHaveCount(1);
});

/** Calls the panel the way Anchor does, with one of its secrets. */
function checkInWith(string $uuid, string $secret, string $mode = 'agent', bool $signed = true): TestResponse
{
    $json = json_encode([
        'version' => '0.1.0-alpha.6',
        'mode' => $mode,
        'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
        'capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY],
    ]);
    $config = Configuration::forSymmetricSigner(new Sha256, InMemory::plainText($secret));
    $now = CarbonImmutable::now();

    $bearer = $signed ? $config->builder()
        ->relatedTo($uuid)
        ->permittedFor(AnchorProtocol::HEARTBEAT_AUDIENCE)
        ->identifiedBy(bin2hex(random_bytes(16)))
        ->issuedAt($now)
        ->canOnlyBeUsedAfter($now)
        ->expiresAt($now->addMinutes(2))
        ->withClaim('sha256', hash('sha256', $json))
        ->getToken($config->signer(), $config->signingKey())
        ->toString() : "{$uuid}.{$secret}";

    return test()->call('POST', '/api/anchor/heartbeat', [], [], [], [
        'HTTP_AUTHORIZATION' => "Bearer {$bearer}",
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $json);
}

it('keeps the old secret working until the new one has checked in', function (bool $relay, bool $signed): void {
    $installation = $relay
        ? Relay::factory()->enrolled()->create()
        : Node::factory()->withAgent()->create(['agent_public_url' => 'https://agent.example.net']);
    $mode = $installation->anchorMode()->value;
    $uuid = $installation->anchorUuid();
    $old = $installation->anchorSecret();
    $enrolledAt = $installation->anchorEnrolledAt();
    $this->travel(1)->hours();

    $response = $this->postJson('/api/anchor/enroll', [
        'token' => app(AnchorEnrollmentService::class)->issue($installation)->token,
        'report' => hostReport(),
    ])->assertOk()->assertJsonPath('old_secret_valid', true);
    $new = $response->json('config.secret');

    // The Anchor that is running goes on, and the panel goes on calling it.
    checkInWith($uuid, $old, $mode, $signed)->assertOk();
    expect($new)->not->toBe($old)
        ->and($installation->refresh()->anchorSecret())->toBe($old)
        ->and($installation->anchorEnrolledAt()->equalTo($enrolledAt))->toBeTrue();

    checkInWith($uuid, $new, $mode, $signed)->assertOk();
    expect($installation->refresh()->anchorSecret())->toBe($new)
        ->and($installation->anchorPendingSecret())->toBeNull()
        ->and($installation->anchorEnrolledAt()->isAfter($enrolledAt))->toBeTrue();

    checkInWith($uuid, $old, $mode, $signed)->assertUnauthorized();
})->with(['a node' => false, 'a relay' => true])->with(['signed heartbeats' => true, 'the secret itself' => false]);

it('forgets the secret of an enrollment that never checked in once there is another', function (): void {
    $node = Node::factory()->withAgent()->create(['agent_public_url' => 'https://agent.example.net']);
    $old = $node->agent_secret;

    [$lost, $second] = collect([1, 2])->map(fn () => $this->postJson('/api/anchor/enroll', [
        'token' => app(AnchorEnrollmentService::class)->issue($node)->token,
        'report' => hostReport(),
    ])->assertOk()->json('config.secret'))->all();

    checkInWith($node->agent_uuid, $lost)->assertUnauthorized();
    checkInWith($node->agent_uuid, $old)->assertOk();
    checkInWith($node->agent_uuid, $second)->assertOk();
    expect($node->refresh()->agent_secret)->toBe($second);
});

it('uses the secret of a first enrollment at once', function (): void {
    $relay = Relay::factory()->create();

    $response = $this->postJson('/api/anchor/enroll', [
        'token' => app(AnchorEnrollmentService::class)->issue($relay)->token,
        'report' => hostReport(),
    ])->assertOk()->assertJsonPath('old_secret_valid', false);

    expect($relay->refresh()->secret)->toBe($response->json('config.secret'))
        ->and($relay->pending_secret)->toBeNull()
        ->and($relay->enrolled_at)->not->toBeNull();
});

it('reports the address a re-keyed node could not be reached at, and leaves it', function (): void {
    [, $node] = createServerModel();
    // At its own address: the factory gives an agent an override.
    $node->update([...Node::factory()->withAgent()->raw(), 'agent_public_url' => null]);
    agentAnswers(fn () => 'refused');
    $fqdn = $node->fqdn;

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => hostReport()])
        ->assertOk()
        ->assertJsonPath('reachability.address', null)
        ->assertJsonPath('reachability.attempts', [
            ['address' => $fqdn, 'error' => 'refused the connection on port 2115'],
        ]);

    expect($node->refresh()->fqdn)->toBe($fqdn);
});

it('takes the certificate from before a node joined a cluster until its Anchor restarts', function (bool $isOldOne): void {
    [, $node] = createServerModel();
    $node->update([
        ...Node::factory()->withAgent()->raw(),
        'agent_public_url' => null,
        'should_verify_tls' => true,
        'tls_ca' => 'the CA from before',
    ]);
    $before = hash('sha256', 'the CA from before');
    agentAnswers(fn (string $host, bool|string $verify) => $isOldOne && str_contains((string) $verify, $before) ? 'ok' : 'tls');

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => hostReport()])
        ->assertOk()
        ->assertJsonPath('reachability.address', $isOldOne ? $node->fqdn : null);

    expect($node->refresh()->tls_ca)->toBe(CLUSTER_CA);
})->with(['the old one' => [true], 'one nobody knows' => [false]]);

it('does not check a re-keyed node behind an agent address override', function (): void {
    [, $node] = createServerModel();
    $node->update([...Node::factory()->withAgent()->raw(), 'agent_public_url' => 'https://agent.example.net']);

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => hostReport()])
        ->assertOk()
        ->assertJsonPath('reachability', null);

    expect($GLOBALS['agentTries'])->toBe([]);
});

it('refuses to re-key a node with an Anchor that cannot answer the address check', function (): void {
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());
    $secret = $node->agent_secret;

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    $this->postJson('/api/anchor/enroll', [
        'token' => $token,
        'report' => hostReport(['capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY]]),
    ])->assertUnprocessable()
        ->assertJsonPath('message', AnchorSelfRegistrationService::UNCHECKED_AGENT);

    $node->refresh();
    expect($node->agent_secret)->toBe($secret)
        ->and($node->agent_enrollment_token_hash)->toBe(hash('sha256', $token));
});

it('refuses to re-key a node with an Anchor that cannot carry the Proxmox API calls', function (): void {
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());
    $secret = $node->agent_secret;

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    // An older build sends no capabilities at all.
    $this->postJson('/api/anchor/enroll', ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('message', AnchorSelfRegistrationService::OUTDATED_AGENT);

    // Nothing rotated, so the agent already on the host keeps working, and the
    // command works again once Anchor is updated.
    $node->refresh();
    expect($node->agent_secret)->toBe($secret)
        ->and($node->agent_enrollment_token_hash)->toBe(hash('sha256', $token));
});

it('stops mirroring the panel-side address into the agent config', function (): void {
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());

    $token = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->json('data.token');

    // It describes how the panel reaches the agent, the agent never read it,
    // and mirroring it meant a correction needed a re-enrollment.
    $this->postJson('/api/anchor/enroll', ['token' => $token, 'report' => hostReport()])
        ->assertOk()
        ->assertJsonMissingPath('config.public_url');
});

it('records that a host enrolled itself, and through which key', function (): void {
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

it('carries a key cut through the admin API, tags and all, to a new node', function (): void {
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
