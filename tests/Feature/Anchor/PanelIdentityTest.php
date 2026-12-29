<?php

use App\Http\Middleware\SignAnchorResponse;
use App\Services\Anchor\PanelIdentity;
use App\Services\Anchor\VouchedCertificates;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\PanelKey;
use Illuminate\Testing\TestResponse;

/*
 * The panel's identity key, and the signature on every /api/anchor response.
 * The vectors are shared with Anchor's tests (identity-vectors.json).
 */

function identityVectors(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/Anchor/identity-vectors.json')), true);
}

function getIdentity(array $headers = []): TestResponse
{
    return test()->getJson('/api/anchor/identity', $headers);
}

/** A self-signed certificate for these subjectAltNames, as PEM, and its SHA-256. */
function selfSignedCertificate(string $san = 'IP:203.0.113.5', int $days = 30): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $config = tempnam(sys_get_temp_dir(), 'openssl');
    file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName={$san}\nbasicConstraints=critical,CA:FALSE\n");
    $csr = openssl_csr_new(['commonName' => 'panel'], $key, ['config' => $config]);
    $certificate = openssl_csr_sign($csr, null, $key, $days, ['config' => $config, 'x509_extensions' => 'ext']);
    unlink($config);
    openssl_x509_export($certificate, $pem);
    openssl_pkey_export($key, $privateKey);

    return [$pem, strtolower(openssl_x509_fingerprint($certificate, 'sha256')), $privateKey];
}

describe('the key', function (): void {
    it('is created on first use as a base64 seed, readable by its owner alone', function (): void {
        $directory = panelKeys();

        $key = app(PanelIdentity::class)->current();
        $file = "{$directory}/identity.key";

        expect(file_get_contents($file))->toMatch('/^[A-Za-z0-9+\/]{43}=\n$/')
            ->and(fileperms($file) & 0777)->toBe(0600)
            ->and(PanelKey::fromFile(file_get_contents($file))->fingerprint())->toBe($key->fingerprint());

        // Another process reads the same key rather than making its own.
        app()->forgetScopedInstances();
        expect(app(PanelIdentity::class)->current()->fingerprint())->toBe($key->fingerprint());
    });

    it('keeps a key another process wrote first', function (): void {
        $vectors = identityVectors();
        panelKeys($vectors['keys']['old']['seed_hex']);

        expect(app(PanelIdentity::class)->fingerprint())->toBe($vectors['keys']['old']['fingerprint']);
    });

    it('matches the shared vectors', function (string $which): void {
        $vector = identityVectors()['keys'][$which];
        $key = new PanelKey(hex2bin($vector['seed_hex']));

        expect($key->publicKeyBase64())->toBe($vector['public_key'])
            ->and($key->fingerprint())->toBe($vector['fingerprint'])
            ->and($key->keyId())->toBe($vector['key_id'])
            ->and(PanelKey::fromFile($key->toFile())->fingerprint())->toBe($vector['fingerprint']);
    })->with(['old', 'new']);

    it('signs responses the way the vectors do', function (): void {
        $vectors = identityVectors();
        $key = new PanelKey(hex2bin($vectors['keys']['old']['seed_hex']));

        foreach ($vectors['responses'] as $response) {
            $message = SignAnchorResponse::message($response['status'], $response['nonce'], $response['ts'], $response['body']);

            expect($message)->toBe($response['signed_message'])
                ->and("v1 key={$key->keyId()} ts={$response['ts']} sig={$key->signEncoded($message)}")
                ->toBe($response['header']);
        }
    });

    it('does not verify the refused vectors', function (): void {
        $vectors = identityVectors();
        $key = new PanelKey(hex2bin($vectors['keys']['old']['seed_hex']));

        foreach ($vectors['refused'] as $response) {
            preg_match('/^v1 key=(\S+) ts=(\d+) sig=(\S+)$/', $response['header'], $parts);
            $message = SignAnchorResponse::message($response['status'], $response['nonce'], (int) $parts[2], $response['body']);
            $signature = base64_decode(strtr($parts[3], '-_', '+/'));

            expect($parts[1] === $key->keyId() && $key->verify($signature, $message))->toBeFalse($response['why']);
        }
    });
});

describe('signed responses', function (): void {
    it('signs the identity document for the nonce Anchor sent', function (): void {
        $nonce = bin2hex(random_bytes(16));
        $key = app(PanelIdentity::class)->current();

        $response = getIdentity([AnchorProtocol::NONCE_HEADER => $nonce])->assertOk();

        assertSignedBy($response, $key, $nonce);
        expect($response->json())->toBe([
            'version' => 1,
            'key' => [
                'id' => $key->keyId(),
                'public_key' => $key->publicKeyBase64(),
                'fingerprint' => $key->fingerprint(),
            ],
            'rotation' => null,
            'certificates' => [],
        ]);
    });

    it('signs for no nonce when the request sent a malformed one', function (string $nonce): void {
        assertSignedBy(getIdentity([AnchorProtocol::NONCE_HEADER => $nonce]), app(PanelIdentity::class)->current());
    })->with([
        'uppercase' => ['00112233445566778899AABBCCDDEEFF'],
        'too short' => ['0011223344556677'],
        'not hex' => [str_repeat('z', 32)],
    ]);

    it('signs with the primary key when the request names a key the panel does not hold', function (): void {
        $response = getIdentity([AnchorProtocol::PANEL_KEY_HEADER => '0123456789abcdef']);

        assertSignedBy($response, app(PanelIdentity::class)->primary());
    });

    it('signs a refused heartbeat', function (): void {
        $nonce = bin2hex(random_bytes(16));

        $response = $this->postJson('/api/anchor/heartbeat', [], [
            'Authorization' => 'Bearer nobody.nothing',
            AnchorProtocol::NONCE_HEADER => $nonce,
        ])->assertUnauthorized();

        assertSignedBy($response, app(PanelIdentity::class)->current(), $nonce);
    });

    it('signs a validation error', function (): void {
        $response = $this->postJson('/api/anchor/enroll', [])->assertUnprocessable();

        assertSignedBy($response, app(PanelIdentity::class)->current());
    });

    it('signs a throttled request for the identity document', function (): void {
        foreach (range(1, 120) as $ignored) {
            getIdentity()->assertOk();
        }

        $response = getIdentity()->assertTooManyRequests();

        assertSignedBy($response, app(PanelIdentity::class)->current());
    });

    it('signs a throttled enrollment', function (): void {
        foreach (range(1, 10) as $ignored) {
            $this->postJson('/api/anchor/enroll', ['token' => 'anc_key_nothing'])->assertUnprocessable();
        }

        $nonce = bin2hex(random_bytes(16));
        $response = $this->postJson('/api/anchor/enroll', ['token' => 'anc_key_nothing'], [
            AnchorProtocol::NONCE_HEADER => $nonce,
        ])->assertTooManyRequests();

        assertSignedBy($response, app(PanelIdentity::class)->current(), $nonce);
    });
});

describe('vouched certificates', function (): void {
    it('lists the certificate the panel serves itself', function (): void {
        [$pem, $fingerprint] = selfSignedCertificate('IP:203.0.113.5, DNS:panel.example.com, IP:2001:db8::1', days: 30);
        $path = tempnam(sys_get_temp_dir(), 'panel-crt');
        file_put_contents($path, $pem);
        config(['convoy.panel_identity.self_served' => true, 'convoy.panel_identity.certificate' => $path]);

        $certificates = getIdentity()->json('certificates');
        unlink($path);

        expect($certificates)->toHaveCount(1)
            ->and($certificates[0]['sha256'])->toBe($fingerprint)
            ->and($certificates[0]['names'])->toBe(['203.0.113.5', 'panel.example.com', '2001:db8::1'])
            ->and($certificates[0]['not_after'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');
    });

    it('leaves it out when the panel does not serve it', function (): void {
        [$pem] = selfSignedCertificate();
        $path = tempnam(sys_get_temp_dir(), 'panel-crt');
        file_put_contents($path, $pem);
        config(['convoy.panel_identity.self_served' => false, 'convoy.panel_identity.certificate' => $path]);

        expect(app(VouchedCertificates::class)->all())->toBe([]);
        unlink($path);
    });

    it('lists the fingerprints in ANCHOR_VOUCHED_CERTIFICATES once each', function (): void {
        $hex = str_repeat('ab', 32);
        $colons = strtoupper(implode(':', str_split(str_repeat('cd', 32), 2)));
        config(['convoy.panel_identity.vouched' => "{$hex}, {$colons},not-a-fingerprint,{$hex}"]);

        expect(app(VouchedCertificates::class)->all())->toBe([
            ['sha256' => $hex, 'names' => [], 'not_after' => null],
            ['sha256' => str_repeat('cd', 32), 'names' => [], 'not_after' => null],
        ]);
    });

    it('lists the certificate its own web server presents for APP_DOMAIN', function (): void {
        [$pem, $fingerprint, $privateKey] = selfSignedCertificate('DNS:panel.example.com');
        $files = [tempnam(sys_get_temp_dir(), 'crt'), tempnam(sys_get_temp_dir(), 'key')];
        file_put_contents($files[0], $pem);
        file_put_contents($files[1], $privateKey);

        // A web server for one handshake, in another process.
        $server = proc_open([PHP_BINARY, '-r', <<<'PHP'
            [$certificate, $key] = array_slice($argv, 1);
            $context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]]);
            $server = stream_socket_server('tls://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
            echo stream_socket_get_name($server, false), "\n";
            $connection = @stream_socket_accept($server, 10);
            $connection && fclose($connection);
            PHP, ...$files], [1 => ['pipe', 'w']], $pipes);
        $address = trim(fgets($pipes[1]));

        config([
            'convoy.panel_identity.self_address' => $address,
            'convoy.panel_identity.domain' => 'panel.example.com',
        ]);

        $certificates = app(VouchedCertificates::class)->all();
        proc_close($server);
        array_map('unlink', $files);

        expect($certificates)->toHaveCount(1)
            ->and($certificates[0]['sha256'])->toBe($fingerprint)
            ->and($certificates[0]['names'])->toBe(['panel.example.com']);

        // Remembered: the server has gone, and the entry is still there.
        expect(app(VouchedCertificates::class)->all()[0]['sha256'] ?? null)->toBe($fingerprint);
    });

    it('skips its own web server when nothing answers', function (): void {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);
        fclose($server);

        config(['convoy.panel_identity.self_address' => $address, 'convoy.panel_identity.domain' => 'panel.example.com']);

        expect(app(VouchedCertificates::class)->all())->toBe([]);
    });
});
