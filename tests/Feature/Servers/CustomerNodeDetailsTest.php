<?php

/** What a customer's own API calls say about the node behind their server. */
beforeEach(function () {
    fakeProxmox();
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->node->update(['fqdn' => '100.105.148.78']);
});

it('leaves the node out for a customer', function () {
    foreach (['/api/client/servers', "/api/client/servers/{$this->server->uuid}"] as $url) {
        $response = $this->actingAs($this->owner)->getJson($url)->assertOk();

        expect($response->getContent())->not->toContain('100.105.148.78')
            ->and($response->json('data') ?? $response->json('items.0'))
            ->toHaveKey('nodeId', $this->node->id)
            ->not->toHaveKey('node');
    }
});

it('still includes it for staff', function () {
    $this->actingAs(admin())
        ->getJson("/api/client/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.node.fqdn', '100.105.148.78');
});
