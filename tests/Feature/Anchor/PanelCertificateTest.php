<?php

use App\Models\Node;
use App\Support\Anchor\PanelCertificate;

/*
 * A panel with automatic HTTPS off serves its own certificate, which no CA
 * vouches for. The enrollment commands carry its fingerprint so Anchor can
 * trust it (`anchor enroll --panel-tls-sha256`).
 */

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => '203.0.113.7'], $key);
    openssl_x509_export(openssl_csr_sign($csr, null, $key, 30), $pem);

    $this->certificate = tempnam(sys_get_temp_dir(), 'panel-crt');
    file_put_contents($this->certificate, $pem);
    $this->fingerprint = strtolower(openssl_x509_fingerprint($pem, 'sha256'));

    config([
        'convoy.panel_tls.self_served' => true,
        'convoy.panel_tls.certificate' => $this->certificate,
    ]);
});

afterEach(fn () => @unlink($this->certificate));

it('pins the certificate in a node\'s enrollment command', function () {
    [, $node] = createServerModel();
    $node->update(Node::factory()->withAgent()->raw());

    $command = $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$node->id}/agent/enrollment")
        ->assertSuccessful()
        ->json('data.command');

    expect($command)->toEndWith(" --panel-tls-sha256 {$this->fingerprint}")
        ->and($this->fingerprint)->toMatch('/^[0-9a-f]{64}$/');
});

it('pins it in an enrollment key\'s command', function () {
    $command = $this->actingAs(admin())
        ->postJson('/api/admin/anchors/enrollment-keys', ['name' => 'Rack 4'])
        ->assertCreated()
        ->json('data.command');

    expect($command)->toEndWith(" --panel-tls-sha256 {$this->fingerprint}");
});

it('leaves it out when a CA issued the panel\'s certificate', function () {
    config(['convoy.panel_tls.self_served' => false]);

    expect(PanelCertificate::enrollmentArgument())->toBe('');
});

it('leaves it out when the certificate is missing', function () {
    config(['convoy.panel_tls.certificate' => '/nonexistent/panel.crt']);

    expect(PanelCertificate::fingerprint())->toBeNull();
});
