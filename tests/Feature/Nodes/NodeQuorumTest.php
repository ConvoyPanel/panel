<?php

use App\Exceptions\Http\Node\NoQuorumException;
use App\Models\Cluster;
use App\Models\Node;
use App\Services\Nodes\ClusterIdentityService;
use App\Services\Nodes\NodeQuorumService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

function fakeQuorum(bool $isQuorate, string $nodeName): void
{
    Http::fake(['*/cluster/status' => Http::response(['data' => [
        ['type' => 'cluster', 'name' => 'prod', 'nodes' => 2, 'quorate' => $isQuorate ? 1 : 0],
        ['type' => 'node', 'name' => $nodeName, 'online' => 1],
    ]])]);
}

beforeEach(function (): void {
    $this->cluster = Cluster::factory()->create(['name' => 'prod']);
    $this->node = Node::factory()->create(['cluster_id' => $this->cluster->id, 'name' => 'pve1']);
});

it('records whether the node has quorum with every poll', function (bool $isQuorate): void {
    fakeQuorum($isQuorate, 'pve1');

    app(ClusterIdentityService::class)->resolve($this->node);

    expect($this->node->fresh()->has_quorum)->toBe($isQuorate);
})->with([true, false]);

it('asks the node before it relies on it', function (): void {
    $this->node->update(['has_quorum' => true]);
    fakeQuorum(false, 'pve1');

    expect(fn () => app(NodeQuorumService::class)->assertPresent($this->node))->toThrow(NoQuorumException::class);
    expect($this->node->fresh()->has_quorum)->toBeFalse();
});

it('goes by the last poll when the node does not answer', function (?bool $recorded, bool $isMissing): void {
    $this->node->update(['has_quorum' => $recorded]);
    Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);

    expect(app(NodeQuorumService::class)->isMissing($this->node))->toBe($isMissing);
})->with([
    'without quorum' => [false, true],
    'with quorum' => [true, false],
    'never read' => [null, false],
]);

it('does not ask a node outside a cluster', function (): void {
    Http::fake();
    $this->node->cluster()->associate(Cluster::factory()->standalone()->create())->save();

    expect(app(NodeQuorumService::class)->isMissing($this->node))->toBeFalse();
    Http::assertNothingSent();
});

it('shows on the node and on the dashboard', function (): void {
    Http::fake();
    $this->node->update(['has_quorum' => false]);
    $this->actingAs(admin());

    $this->getJson("/api/admin/nodes/{$this->node->id}")->assertOk()->assertJsonPath('data.has_quorum', false);
    $this->getJson('/api/admin/overview')->assertOk()->assertJsonPath('data.nodes.0.has_quorum', false);
});
