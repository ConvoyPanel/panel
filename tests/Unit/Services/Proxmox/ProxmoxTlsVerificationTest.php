<?php

use App\Models\Node;
use App\Services\Proxmox\ProxmoxClient;

const TEST_CA = "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUVExTIHZlcmlmaWNhdGlvbiB0ZXN0IENBMAoGCCqGSM49\n-----END CERTIFICATE-----\n";

it('turns verification off only when the node says so', function (): void {
    expect(ProxmoxClient::tlsOptions(new Node(['should_verify_tls' => false, 'tls_ca' => TEST_CA])))->toBe(['verify' => false])
        ->and(ProxmoxClient::tlsOptions(new Node(['should_verify_tls' => true])))->toBe(['verify' => true]);
});

it('verifies against the node\'s CA when it has one', function (): void {
    $path = ProxmoxClient::tlsOptions(new Node(['should_verify_tls' => true, 'tls_ca' => TEST_CA]))['verify'];

    expect($path)->toBeString()
        ->and(file_get_contents($path))->toBe(TEST_CA)
        // One file per certificate, so nodes in one cluster share it.
        ->and(ProxmoxClient::tlsOptions(new Node(['should_verify_tls' => true, 'tls_ca' => TEST_CA]))['verify'])->toBe($path);
});
