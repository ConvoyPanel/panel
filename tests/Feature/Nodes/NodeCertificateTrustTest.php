<?php

use App\Enums\Node\ConnectionErrorCode;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Services\Nodes\NodeStatusPollService;
use App\Services\Proxmox\Node\ProxmoxStatusClient;
use App\Support\PanelNetwork;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

const UNTRUSTED = 'cURL error 60: SSL certificate problem: unable to get local issuer certificate';

beforeEach(function (): void {
    Cache::flush();
    $GLOBALS['tlsServers'] = [];
    $this->files = storage_path('framework/testing/tls-'.getmypid());
    File::ensureDirectoryExists($this->files);
});

afterEach(function (): void {
    foreach ($GLOBALS['tlsServers'] as $server) {
        proc_terminate($server);
        proc_close($server);
    }
    File::deleteDirectory($this->files);
});

/** A CA, or a certificate for $name signed by one. @return array{pem: string, key: string} */
function tlsCertificate(string $name, ?array $ca = null, int $days = 30): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']);
    $certificate = openssl_csr_sign($csr, $ca['pem'] ?? null, $ca['key'] ?? $key, $days, [
        'digest_alg' => 'sha256',
        'x509_extensions' => $ca === null ? 'v3_ca' : 'v3_req',
    ], random_int(1, PHP_INT_MAX));

    openssl_x509_export($certificate, $pem);
    openssl_pkey_export($key, $keyPem);

    return ['pem' => $pem, 'key' => $keyPem];
}

/** Serve HTTPS with $certificate where a node's agent does. */
function serveAgent(array $certificate): void
{
    $path = test()->files.'/agent.pem';
    File::put($path, $certificate['pem'].$certificate['key']);

    $GLOBALS['tlsServers'][] = proc_open(
        ['openssl', 's_server', '-accept', (string) Node::AGENT_PORT, '-cert', $path, '-www', '-quiet'],
        [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
    );

    retry(50, fn () => fclose(fsockopen('127.0.0.1', Node::AGENT_PORT)), 100);
}

function agentAt(string $address, array $attributes = []): Node
{
    return Node::factory()->create(['fqdn' => $address, 'agent_public_url' => null, ...$attributes]);
}

describe('over a real connection', function (): void {
    beforeEach(function (): void {
        Http::allowStrayRequests();
        $this->ca = tlsCertificate('Proxmox Virtual Environment');
        $this->node = agentAt('127.0.0.1', ['tls_ca' => $this->ca['pem']]);
    });

    it('takes a certificate the cluster signed, whatever name is in it', function (): void {
        serveAgent(tlsCertificate('pve-01', $this->ca));

        expect($this->node->anchorHttp()->get('https://127.0.0.1:2115/')->successful())->toBeTrue();
    });

    it('refuses one that something else signed', function (): void {
        serveAgent(tlsCertificate('pve-01', tlsCertificate('Someone else')));

        expect(fn () => $this->node->anchorHttp()->get('https://127.0.0.1:2115/'))
            ->toThrow(ConnectionException::class, 'cURL error 60');
    });

    it('says when the certificate expired', function (): void {
        // Valid until the second it was made in.
        serveAgent(tlsCertificate('pve-01', $this->ca, days: 0));
        sleep(1);

        app(NodeStatusPollService::class)->handle($this->node);

        expect($this->node->refresh()->status_code)->toBe(ConnectionErrorCode::CERTIFICATE_EXPIRED)
            ->and($this->node->status_message)
            ->toBe("The node's certificate expired on ".now()->toFormattedDateString().'.');
    });
});

it('trusts no public certificate together with the cluster CA', function (): void {
    $node = agentAt('pve-01.example.com', ['tls_ca' => 'CA']);

    $options = $node->anchorHttpOptions();

    // cURL's own directory holds every public CA, and the name isn't checked here.
    expect($options['curl'][CURLOPT_SSL_VERIFYHOST])->toBe(0)
        ->and($options['curl'][CURLOPT_CAPATH])->toBeDirectory()
        ->and(File::isEmptyDirectory($options['curl'][CURLOPT_CAPATH]))->toBeTrue();
});

it('falls back to a public certificate for the exact name, and remembers it', function (): void {
    $node = agentAt('pve-01.example.com', ['tls_ca' => 'CA']);
    $tried = [];
    Http::fake(function (Request $request, array $options) use (&$tried) {
        $tried[] = $options['verify'] === true ? 'public' : 'cluster';

        // The name is checked, as cURL does unless it is told not to.
        return $options['verify'] === true && ! isset($options['curl'][CURLOPT_SSL_VERIFYHOST])
            ? Http::response(['ok' => true])
            : Http::failedConnection(UNTRUSTED)($request);
    });

    expect($node->agentTrustedCa())->toBe('CA');

    $node->anchorHttp()->get('https://pve-01.example.com:2115/');
    $node->anchorHttp()->get('https://pve-01.example.com:2115/');

    expect($tried)->toBe(['cluster', 'public', 'public'])
        // Relays and migrations check the same certificate.
        ->and($node->agentTrustedCa())->toBeNull();
});

it('checks an address set by hand against the cluster CA when no public one covers it', function (): void {
    $node = agentAt('pve-01.example.com', ['tls_ca' => 'CA', 'agent_public_url' => 'https://pve-01.example.com:2443']);
    Http::fake(fn (Request $request, array $options) => is_string($options['verify'] ?? true)
        ? Http::response(['ok' => true])
        : Http::failedConnection(UNTRUSTED)($request));

    expect($node->agentTrustedCa())->toBeNull();

    $node->anchorHttp()->get('https://pve-01.example.com:2443/');

    expect($node->agentTrustedCa())->toBe('CA');
});

it('tries nothing else when the connection failed for another reason', function (): void {
    $node = agentAt('pve-01.example.com', ['tls_ca' => 'CA']);
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);

    expect(fn () => $node->anchorHttp()->get('https://pve-01.example.com:2115/'))->toThrow(ConnectionException::class);
    Http::assertSentCount(1);
});

it('names a clock that is off instead of telling the admin to update Anchor', function (int $minutes, string $message): void {
    $this->freezeSecond();
    [, $node, $server] = createServerModel();
    Http::fake(['*' => Http::response(['error' => 'invalid or expired session token'], 401, [
        'Date' => now()->addMinutes($minutes)->toRfc7231String(),
    ])]);

    try {
        app(ProxmoxStatusClient::class)->setNode($node)->getStatus();
    } catch (RequestException $exception) {
    }

    expect(ConnectionErrorCode::fromException($exception))->toBe(ConnectionErrorCode::CLOCK_SKEW)
        ->and($exception->getMessage())->toStartWith($message);

    // For a customer the node can't be reached. It used to be a "Server Error".
    $this->actingAs(admin())
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertStatus(503)
        ->assertJson(['code' => 'node_unreachable']);
})->with([
    [10, "The node's clock is 10 minutes ahead."],
    [-1, "The node's clock is 1 minute behind."],
]);

it('takes a refused token for what it is when the clocks agree', function (): void {
    $node = Node::factory()->create();
    Http::fake(['*' => Http::response(['error' => 'invalid or expired session token'], 401, ['Date' => now()->toRfc7231String()])]);

    try {
        app(ProxmoxStatusClient::class)->setNode($node)->getStatus();
    } catch (RequestException $exception) {
    }

    expect(ConnectionErrorCode::fromException($exception))->toBe(ConnectionErrorCode::AGENT_UNAVAILABLE);
});

it('recognizes a refused connection by how cURL 8 says it', function (): void {
    expect(ConnectionErrorCode::fromException(new Exception(
        'cURL error 7: Failed to connect to 192.0.2.1 port 2115 after 57 ms: Could not connect to server',
    )))->toBe(ConnectionErrorCode::CONNECTION_REFUSED);
});

it('says when it is the panel that has no IPv6', function (): void {
    $expected = PanelNetwork::hasIpv6() ? ConnectionErrorCode::CONNECTION_REFUSED : ConnectionErrorCode::NO_IPV6;

    expect(ConnectionErrorCode::fromException(new Exception(
        'cURL error 7: Failed to connect to 2602:f9f3:2::1 port 2115 after 0 ms: Could not connect to server',
    )))->toBe($expected)
        ->and(PanelNetwork::hasIpv6("00000000000000000000000000000001 01 80 10 80 lo\nfe800000000000000042acfffe110002 1f 40 20 80 eth0\n"))->toBeFalse()
        ->and(PanelNetwork::hasIpv6("2602f9f3000200000000000000000001 02 40 00 80 eth0\n"))->toBeTrue();
});
