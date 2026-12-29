<?php

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\SyncFirewallPolicyJob;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\Cluster;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Servers\FirewallPolicyService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\FakeGuest;

/**
 * Fakes a server's ruleset and the cluster's security groups.
 *
 * @param  list<array<string, mixed>>  $rules
 * @param  list<string>  $groups
 */
function fakePolicyHttp(array $rules, array $groups = []): void
{
    Http::fake([
        '*/qemu/*/firewall/rules' => Http::response(['data' => $rules]),
        '*/cluster/firewall/groups' => Http::response(['data' => array_map(fn ($group) => ['group' => $group], $groups)]),
        '*/cluster/firewall/groups/*' => Http::response(['data' => []]),
        '*' => Http::response(['data' => null]),
    ]);
}

function clientRule(int $pos, string $type = 'in'): array
{
    return ['pos' => $pos, 'type' => $type, 'action' => 'ACCEPT', 'enable' => 1, 'proto' => 'tcp', 'dport' => (string) (1000 + $pos)];
}

function policyBody(array $overrides = []): array
{
    return [
        'name' => 'Block outbound mail',
        'rules' => [['direction' => 'out', 'action' => 'DROP', 'protocol' => 'tcp', 'destination_port' => '25']],
        ...$overrides,
    ];
}

function groupRow(int $pos, string $group): array
{
    return ['pos' => $pos, 'type' => 'group', 'action' => $group, 'enable' => 1];
}

describe('syncing a server', function (): void {
    it('pins the policies at the top, tagged ones above panel-wide ones', function (): void {
        [, $node, $server] = createServerModel();
        $node->update(['tags' => ['fra']]);

        $everywhere = FirewallPolicy::factory()->create();
        $tagged = FirewallPolicy::factory()->forTags(['fra'])->create();
        FirewallPolicy::factory()->forTags(['ams'])->create();

        fakePolicyHttp([clientRule(0)], [$everywhere->groupName(), $tagged->groupName()]);

        app(FirewallPolicyService::class)->syncServer($server->fresh());

        $created = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/firewall/rules'))
            ->map(fn (Request $request) => $request['action'])
            ->values()
            ->all();

        // Each lands at the top, so the last one sent is first.
        expect($created)->toBe([$everywhere->groupName(), $tagged->groupName()]);
    });

    it('puts a policy for tagged servers above the others', function (): void {
        [, $node, $server] = createServerModel();
        $node->update(['tags' => ['fra']]);
        $server->update(['tags' => ['mail-ok', 'vip']]);

        $everywhere = FirewallPolicy::factory()->create();
        $onNode = FirewallPolicy::factory()->forTags(['fra'])->create();
        $onServer = FirewallPolicy::factory()->forServerTags(['mail-ok'])->create();
        FirewallPolicy::factory()->forServerTags(['mail-ok', 'other'])->create();
        // A node's tag isn't its servers'.
        FirewallPolicy::factory()->forServerTags(['fra'])->create();

        expect(FirewallPolicy::appliedTo($server->fresh())->pluck('id')->all())
            ->toBe([$onServer->id, $onNode->id, $everywhere->id]);
    });

    it('changes nothing when the rows are already in place', function (): void {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();

        fakePolicyHttp([groupRow(0, $policy->groupName()), clientRule(1)], [$policy->groupName()]);

        app(FirewallPolicyService::class)->syncServer($server->fresh());

        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'PUT', 'DELETE'], true));
    });

    it('takes the row off an exempt server', function (): void {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();
        $policy->servers()->attach($server->id, ['is_exempt' => true]);

        fakePolicyHttp([groupRow(0, $policy->groupName()), clientRule(1)], [$policy->groupName()]);

        app(FirewallPolicyService::class)->syncServer($server->fresh());

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/firewall/rules/0'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    });

    it('makes the group when the cluster has none', function (): void {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();

        fakePolicyHttp([clientRule(0)]);

        app(FirewallPolicyService::class)->syncServer($server->fresh());

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/cluster/firewall/groups')
            && $request['group'] === $policy->groupName());
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/cluster/firewall/groups/'.$policy->groupName())
            && $request['type'] === 'out'
            && $request['action'] === 'DROP'
            && $request['dport'] === '25,465,587');
    });

    it('leaves a turned-off policy off only where clients may turn it off', function (): void {
        [, , $server] = createServerModel();
        $locked = FirewallPolicy::factory()->create();
        $optional = FirewallPolicy::factory()->create(['clients_can_disable' => true]);

        $locked->servers()->attach($server->id, ['is_turned_off' => true]);
        $optional->servers()->attach($server->id, ['is_turned_off' => true]);

        expect(FirewallPolicy::appliedTo($server->fresh())->pluck('id')->all())->toBe([$locked->id]);
    });
});

describe('the client ruleset', function (): void {
    it('leaves group rows out and keeps the real positions', function (): void {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), clientRule(1)]);

        $this->actingAs($user)
            ->getJson("/api/client/v1/servers/{$server->uuid}/firewall/rules")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.position', 1);
    });

    it("can't edit or delete a policy row", function (): void {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), clientRule(1)]);

        $this->actingAs($user)
            ->deleteJson("/api/client/v1/servers/{$server->uuid}/firewall/rules/0")
            ->assertNotFound();
    });

    it("can't move a rule above the policies", function (): void {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), clientRule(1), clientRule(2)]);

        $this->actingAs($user)
            ->putJson("/api/client/v1/servers/{$server->uuid}/firewall/rules/2/move", ['position' => 0])
            ->assertNoContent();

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/firewall/rules/2')
            && $request['moveto'] === 1);
    });

    it('puts a new rule below the policies', function (): void {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), groupRow(1, 'convoy-p2')]);

        $this->actingAs($user)
            ->postJson("/api/client/v1/servers/{$server->uuid}/firewall/rules", [
                'direction' => 'in', 'action' => 'ACCEPT', 'is_enabled' => true, 'protocol' => 'tcp', 'destination_port' => '443', 'position' => 0,
            ])
            ->assertNoContent();

        // Created at the top, then moved past the two policy rows.
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/firewall/rules/0')
            && $request['moveto'] === 3);
    });
});

/** A guest that keeps its ruleset between calls, so what a change leaves behind can be read. */
function guestWithRules(array $rules): FakeGuest
{
    $guest = new FakeGuest([], []);
    $guest->firewall['rules'] = array_map(fn (array $rule) => Arr::except($rule, 'pos'), $rules);

    return $guest->fake();
}

/** @return list<string> each rule's group or port, in order */
function rulesetOf(FakeGuest $guest): array
{
    return array_map(fn (array $rule) => $rule['type'] === 'group' ? $rule['action'] : $rule['dport'], $guest->firewall['rules']);
}

describe('a rule above a policy', function (): void {
    beforeEach(function (): void {
        [$this->user, , $this->server] = createServerModel();
        $this->policy = FirewallPolicy::factory()->create();
        $this->group = $this->policy->groupName();
        $this->allow = ['direction' => 'in', 'action' => 'ACCEPT', 'is_enabled' => true, 'protocol' => 'tcp', 'destination_port' => '9999', 'position' => 0];
    });

    it('goes back under it when another is added', function (): void {
        $guest = guestWithRules([clientRule(0), clientRule(1), groupRow(2, $this->group), clientRule(3)]);

        $this->actingAs($this->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules", $this->allow)
            ->assertNoContent();

        expect(rulesetOf($guest))->toBe([$this->group, '9999', '1000', '1001', '1003']);
    });

    it('goes back under it when another is deleted', function (): void {
        $guest = guestWithRules([clientRule(0), clientRule(1), groupRow(2, $this->group)]);

        $this->actingAs($this->user)
            ->deleteJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules/1")
            ->assertNoContent();

        expect(rulesetOf($guest))->toBe([$this->group, '1000']);
    });

    it('goes back under it with the next sync', function (): void {
        $guest = guestWithRules([clientRule(0), groupRow(1, $this->group)]);

        app(FirewallPolicyService::class)->syncServer($this->server->fresh());

        expect(rulesetOf($guest))->toBe([$this->group, '1000'])
            // In place before the old row goes, so the policy never stops applying.
            ->and(array_values(array_filter($guest->calls, fn (string $call) => str_contains($call, 'firewall/rules'))))
            ->toBe(['POST firewall/rules', 'DELETE firewall/rules/2']);
    });

    it('is never joined by a new one, also while the policies can\'t be put back', function (): void {
        $guest = guestWithRules([clientRule(0), groupRow(1, $this->group)]);
        $guest->refuse = ['POST /cluster/firewall/groups' => 'no quorum'];

        $this->actingAs($this->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules", $this->allow)
            ->assertNoContent();

        expect(rulesetOf($guest))->toBe(['1000', $this->group, '9999']);
    });

    it('stays off until it is under it', function (): void {
        $guest = guestWithRules([groupRow(0, $this->group)]);

        $this->actingAs($this->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules", [...$this->allow, 'comment' => 'Web'])
            ->assertNoContent();

        $writes = collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => $request->method() !== 'GET')
            ->values();

        expect($writes[0]['enable'])->toBe(0)
            ->and($writes[1]['moveto'])->toBe(2)
            ->and($writes[2]['enable'])->toBe(1)
            ->and($guest->firewall['rules'][1])->toMatchArray(['dport' => '9999', 'enable' => 1, 'comment' => 'Web']);
    });

    it('is removed when Proxmox fails halfway', function (): void {
        $guest = guestWithRules([groupRow(0, $this->group)]);
        $guest->refuse = ['PUT /firewall/rules/0' => 'got timeout'];

        $this->actingAs($this->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules", $this->allow)
            ->assertServerError();

        expect(rulesetOf($guest))->toBe([$this->group]);
    });

    it('is removed by the next sync when the request that added it died', function (): void {
        $guest = guestWithRules([
            [...clientRule(0), 'enable' => 0, 'comment' => FirewallPolicyService::UNFINISHED],
            groupRow(1, $this->group),
            [...clientRule(2), 'enable' => 0, 'comment' => FirewallPolicyService::UNFINISHED],
            // Switched off by the client, which is not the same.
            [...clientRule(3), 'enable' => 0],
        ]);

        $this->actingAs($this->user)
            ->getJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules")
            ->assertJsonCount(1, 'data');

        app(FirewallPolicyService::class)->syncServer($this->server->fresh());

        expect(rulesetOf($guest))->toBe([$this->group, '1003']);
    });

    it('waits for a change that is still running', function (): void {
        $guest = guestWithRules([groupRow(0, $this->group)]);
        Sleep::fake(syncWithCarbon: true);
        Cache::lock("server:{$this->server->id}:firewall-rules", 300)->get();

        $this->actingAs($this->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules", $this->allow)
            ->assertConflict()
            ->assertJsonPath('code', 'firewall_busy');

        expect(rulesetOf($guest))->toBe([$this->group]);
    });
});

it("leaves a policy's group as it was when Proxmox refuses one of the new rules", function (): void {
    $policy = FirewallPolicy::factory()->create(['rules' => [
        ['direction' => 'out', 'action' => 'DROP', 'protocol' => 'tcp', 'destination_port' => 'nonsense'],
        ['direction' => 'out', 'action' => 'DROP', 'protocol' => 'tcp', 'destination_port' => '465'],
    ]]);
    $group = $policy->groupName();
    $written = [];

    Http::fake(function (Request $request) use ($group, &$written) {
        if ($request->method() === 'GET') {
            return Http::response(['data' => str_ends_with($request->url(), '/groups') ? [['group' => $group]] : [clientRule(0, 'out')]]);
        }

        $written[] = $request->method().' '.($request['dport'] ?? Str::afterLast($request->url(), '/'));

        return ($request['dport'] ?? null) === 'nonsense'
            ? Http::response(['errors' => ['dport' => 'invalid port']], 400)
            : Http::response(['data' => null]);
    });

    expect(fn () => app(FirewallPolicyService::class)->syncGroup($policy, Node::factory()->create()))
        ->toThrow(RequestException::class);

    expect($written)->toBe(['POST 465', 'POST nonsense', 'DELETE 0']);
});

describe('the client policies list', function (): void {
    it('lists the policies covering the server, without exempt ones', function (): void {
        [$user, , $server] = createServerModel();
        $shown = FirewallPolicy::factory()->create(['client_note' => 'Open a ticket to send mail.']);
        $exempt = FirewallPolicy::factory()->create(['name' => 'Exempt']);
        $exempt->servers()->attach($server->id, ['is_exempt' => true]);
        FirewallPolicy::factory()->create(['is_enabled' => false]);

        $this->actingAs($user)
            ->getJson("/api/client/v1/servers/{$server->uuid}/firewall/policies")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $shown->uuid)
            ->assertJsonPath('data.0.note', 'Open a ticket to send mail.')
            ->assertJsonPath('data.0.rules.0.destination_port', '25,465,587')
            ->assertJsonPath('data.0.is_on', true);
    });

    it("can't turn off a policy the admin locked", function (): void {
        [$user, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();

        $this->actingAs($user)
            ->putJson("/api/client/v1/servers/{$server->uuid}/firewall/policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertForbidden();
    });

    it('turns off a policy the admin allowed', function (): void {
        Bus::fake();
        [$user, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create(['clients_can_disable' => true]);

        $this->actingAs($user)
            ->putJson("/api/client/v1/servers/{$server->uuid}/firewall/policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.is_on', false);

        expect(FirewallPolicy::appliedTo($server->fresh())->count())->toBe(0);
        Bus::assertDispatched(SyncServerFirewallPoliciesJob::class);
    });

    it('hides a policy for other nodes', function (): void {
        [$user, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->forTags(['ams'])->create(['clients_can_disable' => true]);

        $this->actingAs($user)
            ->putJson("/api/client/v1/servers/{$server->uuid}/firewall/policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertNotFound();
    });
});

describe('the admin API', function (): void {
    it('creates a policy and queues its sync', function (): void {
        Bus::fake();
        $admin = User::factory()->create(['is_root_admin' => true]);
        [, , $server] = createServerModel();

        $this->actingAs($admin)
            ->postJson('/api/admin/firewall-policies', [
                'name' => 'Block outbound mail',
                'applies_to_all_nodes' => true,
                'rules' => [
                    ['direction' => 'out', 'action' => 'DROP', 'protocol' => 'tcp', 'destination_port' => '25'],
                ],
                'client_note' => 'Open a ticket to send mail.',
                'exempt_servers' => [$server->uuid],
            ])
            ->assertCreated()
            ->assertJsonPath('data.rules.0.is_enabled', true)
            ->assertJsonPath('data.exempt_servers.0.uuid', $server->uuid);

        Bus::assertDispatched(SyncFirewallPolicyJob::class);
    });

    it('covers tagged servers, on any node', function (): void {
        [, , $server] = createServerModel();
        [, , $other] = createServerModel();
        createServerModel();
        $server->update(['tags' => ['nomail', 'vip']]);
        $other->update(['tags' => ['nomail']]);

        $this->actingAs(admin())
            ->postJson('/api/admin/firewall-policies', policyBody(['applies_to_all_nodes' => false, 'server_tags' => ['noMail']]))
            ->assertCreated()
            ->assertJsonPath('data.applies_to_all_nodes', false)
            ->assertJsonPath('data.node_tags', [])
            ->assertJsonPath('data.server_tags', ['nomail'])
            ->assertJsonPath('data.server_count', 2);

        // The node's list has it only where one of the node's servers is tagged.
        $empty = Node::factory()->create();
        $this->getJson("/api/admin/firewall-policies?filter[node_id]={$server->node_id}")->assertJsonCount(1, 'data');
        $this->getJson("/api/admin/firewall-policies?filter[node_id]={$empty->id}")->assertJsonCount(0, 'data');
    });

    it('takes node tags or server tags, not both or neither', function (): void {
        $this->actingAs(admin())
            ->postJson('/api/admin/firewall-policies', policyBody([
                'applies_to_all_nodes' => false, 'node_tags' => ['fra'], 'server_tags' => ['nomail'],
            ]))
            ->assertJsonValidationErrors('server_tags');

        $this->postJson('/api/admin/firewall-policies', policyBody(['applies_to_all_nodes' => false, 'server_tags' => []]))
            ->assertJsonValidationErrors('node_tags');
    });

    it('drops the exemptions and node tags of a policy that moves to tagged servers', function (): void {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->forTags(['fra'])->create();
        $policy->servers()->attach($server->id, ['is_exempt' => true]);

        $this->actingAs(admin())
            ->putJson("/api/admin/firewall-policies/{$policy->uuid}", ['applies_to_all_nodes' => false, 'server_tags' => ['nomail']])
            ->assertOk()
            ->assertJsonPath('data.node_tags', [])
            ->assertJsonPath('data.server_tags', ['nomail'])
            ->assertJsonCount(0, 'data.exempt_servers');

        $this->putJson("/api/admin/firewall-policies/{$policy->uuid}", ['exempt_servers' => [$server->uuid]])
            ->assertJsonValidationErrors('exempt_servers');
    });

    it('counts the tagged servers a cluster with its firewall off leaves uncovered', function (): void {
        [, $node, $server] = createServerModel();
        Server::factory()->for($node)->create(['storage_id' => $server->storage_id]);
        $server->update(['tags' => ['nomail']]);
        $node->update(['cluster_id' => Cluster::factory()->create(['firewall_enforced' => false])->id]);
        FirewallPolicy::factory()->forServerTags(['nomail'])->create();

        $this->actingAs(admin())
            ->getJson('/api/admin/firewall-policies')
            ->assertOk()
            ->assertJsonCount(1, 'meta.unenforced')
            ->assertJsonPath('meta.unenforced.0.server_count', 1);
    });

    it('updates a group left in a cluster the policy no longer reaches, without making new ones', function (): void {
        [, $node] = createServerModel();
        $node->update(['cluster_id' => Cluster::factory()->create()->id]);
        $left = FirewallPolicy::factory()->forServerTags(['nomail'])->create();
        $never = FirewallPolicy::factory()->forServerTags(['nomail'])->create();
        fakePolicyHttp([], [$left->groupName()]);
        $service = app(FirewallPolicyService::class);

        $service->syncGroup($left, $node, create: $service->reachesClusterOf($left, $node));
        $service->syncGroup($never, $node, create: $service->reachesClusterOf($never, $node));

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/groups/'.$left->groupName()));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/cluster/firewall/groups'));
    });

    it('takes ports with spaces between them and refuses ones Proxmox would', function (): void {
        $rule = ['direction' => 'out', 'action' => 'DROP', 'protocol' => 'tcp', 'destination_port' => '25, 465, 587'];

        $this->actingAs(admin())
            ->postJson('/api/admin/firewall-policies', policyBody(['applies_to_all_nodes' => true, 'rules' => [$rule]]))
            ->assertCreated()
            ->assertJsonPath('data.rules.0.destination_port', '25,465,587');

        $this->postJson('/api/admin/firewall-policies', policyBody(['rules' => [[...$rule, 'destination_port' => '25 465']]]))
            ->assertJsonValidationErrors('rules.0.destination_port');
    });

    it('lists the policies in the order they are checked', function (): void {
        $everywhere = FirewallPolicy::factory()->create(['name' => 'A']);
        $second = FirewallPolicy::factory()->create(['name' => 'B']);
        $nodes = FirewallPolicy::factory()->forTags(['fra'])->create(['name' => 'C']);
        $servers = FirewallPolicy::factory()->forServerTags(['nomail'])->create(['name' => 'D']);

        $this->actingAs(admin())
            ->getJson('/api/admin/firewall-policies')
            ->assertJsonPath('data.*.uuid', [$servers->uuid, $nodes->uuid, $everywhere->uuid, $second->uuid]);
    });

    it('refuses a rule with a macro and a port', function (): void {
        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->postJson('/api/admin/firewall-policies', [
                'name' => 'Web',
                'applies_to_all_nodes' => true,
                'rules' => [['direction' => 'in', 'action' => 'ACCEPT', 'macro' => 'HTTP', 'destination_port' => '80']],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rules.0.macro');
    });

    it('takes the policy off its servers when deleted', function (): void {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();
        $group = $policy->groupName();

        fakePolicyHttp([groupRow(0, $group), clientRule(1)], [$group]);

        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/firewall-policies/{$policy->uuid}")
            ->assertNoContent();

        Queue::assertPushed(SyncFirewallPolicyJob::class, function (SyncFirewallPolicyJob $job) {
            app()->call([$job, 'handle']);

            return true;
        });

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/firewall/rules/0'));
    });

    it("empties a deleted policy's group before removing it, which Proxmox insists on", function (): void {
        Http::fake([
            '*/cluster/firewall/groups' => Http::response(['data' => [['group' => 'convoy-p7']]]),
            '*/cluster/firewall/groups/convoy-p7' => Http::response(['data' => [clientRule(0), clientRule(1)]]),
            '*' => Http::response(['data' => null]),
        ]);

        app(FirewallPolicyService::class)->deleteGroup('convoy-p7', Node::factory()->create());

        $deleted = collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => $request->method() === 'DELETE')
            ->map(fn (Request $request) => Str::after($request->url(), '/firewall/groups/'))
            ->values()
            ->all();

        expect($deleted)->toBe(['convoy-p7/1', 'convoy-p7/0', 'convoy-p7']);
    });
});
