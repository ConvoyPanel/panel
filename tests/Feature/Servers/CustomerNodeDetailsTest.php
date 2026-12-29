<?php

/** What a customer's own API calls say about the node behind their server. */
beforeEach(function (): void {
    fakeProxmox();
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->node->update(['fqdn' => '100.105.148.78']);
});

it('leaves the node out for a customer', function (): void {
    foreach (['/api/client/v1/servers' => 'data.0', "/api/client/v1/servers/{$this->server->uuid}" => 'data'] as $url => $path) {
        $response = $this->actingAs($this->owner)->getJson($url)->assertOk();

        expect($response->getContent())->not->toContain('100.105.148.78')
            ->and($response->json($path))
            ->toHaveKey('node_id', $this->node->id)
            ->not->toHaveKey('node');
    }
});

it('still includes it for staff', function (): void {
    $this->actingAs(admin())
        ->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.node.fqdn', '100.105.148.78');
});
