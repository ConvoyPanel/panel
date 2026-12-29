<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Events\Node\NodeCameBack;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Jobs\Server\SyncFirewallPolicyJob;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\FirewallPolicy;
use App\Models\FirewallPolicySync;
use App\Models\Node;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeGuest;

/*
 * A policy changed while a node is away is applied when it's back, and until
 * then the panel says which node misses it and why.
 */

beforeEach(function (): void {
    Queue::fake();
    Cache::flush();
    [, $this->node, $this->server] = createServerModel();
    $this->online = fn () => $this->node->forceFill(['status' => NodeStatus::ONLINE, 'status_checked_at' => now()])->save();
    $this->away = fn () => $this->node->forceFill(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()])->save();
    ($this->online)();

    $this->guest = (new FakeGuest([], []))->fake();
    $this->rows = fn () => array_column($this->guest->firewall['rules'], 'action');
    $this->reconcile = fn () => app()->call([new ReconcileFirewallPoliciesJob($this->node->id), 'handle']);
    $this->unapplied = fn () => $this->actingAs(admin())->getJson('/api/admin/firewall-policies')->assertOk()->json('data.0.unapplied_nodes');
});

it('gives a node the policies it misses', function (): void {
    $policy = FirewallPolicy::factory()->create();

    ($this->reconcile)();

    expect(($this->rows)())->toBe([$policy->groupName()])
        ->and($this->guest->groups[$policy->groupName()]['rules'][0]['dport'])->toBe('25,465,587');
});

it('says that a node which is away misses a change, and applies it when the node is back', function (): void {
    $policy = FirewallPolicy::factory()->create();
    ($this->reconcile)();
    ($this->away)();

    $policy->update(['rules' => [['direction' => 'out', 'action' => 'DROP', 'protocol' => 'tcp', 'destination_port' => '26']]]);
    app()->call([new SyncFirewallPolicyJob($policy->id, [$this->server->id]), 'handle']);
    Queue::assertPushed(ReconcileFirewallPoliciesJob::class);
    ($this->reconcile)();

    expect(($this->unapplied)())->toBe([['id' => $this->node->id, 'name' => $this->node->display_name, 'error' => null]])
        ->and($this->guest->groups[$policy->groupName()]['rules'][0]['dport'])->toBe('25,465,587');

    ($this->online)();
    ($this->reconcile)();

    expect(($this->unapplied)())->toBe([])
        ->and($this->guest->groups[$policy->groupName()]['rules'][0]['dport'])->toBe('26');
});

it('says why Proxmox refused a policy, also on the overview', function (): void {
    $policy = FirewallPolicy::factory()->create(['name' => 'Mail']);
    $this->guest->refuse = ["POST /cluster/firewall/groups/{$policy->groupName()}" => 'invalid port'];

    ($this->reconcile)();

    expect(($this->unapplied)()[0]['error'])->toContain('invalid port');

    $this->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.unapplied_policies.0.name', 'Mail')
        ->assertJsonPath('data.unapplied_policies.0.nodes.0.name', $this->node->display_name);
});

it('keeps what a node misses when it stops answering halfway', function (): void {
    $policy = FirewallPolicy::factory()->create();
    FirewallPolicySync::create(['firewall_policy_id' => $policy->id, 'node_id' => $this->node->id]);
    // Not said before the first try.
    expect(($this->unapplied)())->toBe([]);

    Http::swap(new Factory);
    Http::fake(fn () => throw new ConnectionException('timed out'));
    ($this->reconcile)();

    expect(($this->unapplied)())->toHaveCount(1);
});

it('names the server that could not be given a policy, and skips one without a guest', function (): void {
    FirewallPolicy::factory()->create();

    $this->guest->refuse = ['GET /firewall/rules' => "Configuration file 'nodes/pve/qemu-server/1.conf' does not exist"];
    ($this->reconcile)();
    expect(($this->unapplied)())->toBe([]);

    $this->guest->refuse = ['GET /firewall/rules' => 'got no quorum'];
    ($this->reconcile)();
    expect(($this->unapplied)()[0]['error'])->toStartWith($this->server->name.': ')->toContain('got no quorum');
});

it('removes what a deleted policy left while the node was away', function (): void {
    $policy = FirewallPolicy::factory()->create(['name' => 'Mail']);
    ($this->reconcile)();
    $group = $policy->groupName();
    // The other panel on this cluster numbers its policies the same way.
    $this->guest->groups['convoy-p'.($policy->id + 1)] = ['comment' => 'Convoy: Theirs', 'rules' => []];

    foreach ([$policy->id => 'Mail', $policy->id + 1 => 'Ours'] as $id => $name) {
        Audit::record(AuditEvent::ADMIN_FIREWALL_POLICY_DELETED, subject: (new FirewallPolicy)->forceFill(['id' => $id]), properties: ['name' => $name]);
    }
    $policy->delete();
    ($this->reconcile)();

    expect(($this->rows)())->toBe([])
        ->and(array_keys($this->guest->groups))->toBe(['convoy-p'.($policy->id + 1)])
        ->and($group)->not->toBeIn(array_keys($this->guest->groups));
});

it('asks a node nothing while there are no policies', function (): void {
    ($this->reconcile)();

    Http::assertNothingSent();
});

it('does not try a single server on a node that is away', function (): void {
    FirewallPolicy::factory()->create();
    ($this->away)();

    app()->call([new SyncServerFirewallPoliciesJob($this->server->id), 'handle']);

    Http::assertNothingSent();
    expect(($this->unapplied)())->toHaveCount(1);
});

it('says why a single server could not be synced after the last try', function (): void {
    FirewallPolicy::factory()->create();
    $this->guest->refuse = ['GET /firewall/rules' => 'got no quorum'];
    $job = new SyncServerFirewallPoliciesJob($this->server->id);

    try {
        app()->call([$job, 'handle']);
    } catch (RequestException $e) {
        $job->failed($e);
    }

    expect(($this->unapplied)()[0]['error'])->toContain('got no quorum');
});

it('brings a node up to date when it is back', function (): void {
    NodeCameBack::dispatch($this->node);

    Queue::assertPushed(ReconcileFirewallPoliciesJob::class, 1);
    Queue::assertPushed(ReconcileNodeAccessJob::class, 1);
});

it('checks every node that is online', function (): void {
    Node::factory()->create(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()]);

    $this->artisan('nodes:catch-up')->assertSuccessful();

    Queue::assertPushed(ReconcileFirewallPoliciesJob::class, 1);
});
