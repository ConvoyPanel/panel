<?php

use App\Jobs\Server\SyncFirewallPolicyJob;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\FirewallPolicy;
use App\Models\User;
use App\Services\Servers\FirewallPolicyService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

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

function groupRow(int $pos, string $group): array
{
    return ['pos' => $pos, 'type' => 'group', 'action' => $group, 'enable' => 1];
}

describe('syncing a server', function () {
    it('pins the policies at the top, tagged ones above panel-wide ones', function () {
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

    it('changes nothing when the rows are already in place', function () {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();

        fakePolicyHttp([groupRow(0, $policy->groupName()), clientRule(1)], [$policy->groupName()]);

        app(FirewallPolicyService::class)->syncServer($server->fresh());

        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'PUT', 'DELETE'], true));
    });

    it('takes the row off an exempt server', function () {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();
        $policy->servers()->attach($server->id, ['is_exempt' => true]);

        fakePolicyHttp([groupRow(0, $policy->groupName()), clientRule(1)], [$policy->groupName()]);

        app(FirewallPolicyService::class)->syncServer($server->fresh());

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/firewall/rules/0'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    });

    it('makes the group when the cluster has none', function () {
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

    it('leaves a turned-off policy off only where clients may turn it off', function () {
        [, , $server] = createServerModel();
        $locked = FirewallPolicy::factory()->create();
        $optional = FirewallPolicy::factory()->create(['clients_can_disable' => true]);

        $locked->servers()->attach($server->id, ['is_turned_off' => true]);
        $optional->servers()->attach($server->id, ['is_turned_off' => true]);

        expect(FirewallPolicy::appliedTo($server->fresh())->pluck('id')->all())->toBe([$locked->id]);
    });
});

describe('the client ruleset', function () {
    it('leaves group rows out and keeps the real positions', function () {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), clientRule(1)]);

        $this->actingAs($user)
            ->getJson("/api/client/servers/{$server->uuid}/firewall/rules")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.position', 1);
    });

    it("can't edit or delete a policy row", function () {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), clientRule(1)]);

        $this->actingAs($user)
            ->deleteJson("/api/client/servers/{$server->uuid}/firewall/rules/0")
            ->assertNotFound();
    });

    it("can't move a rule above the policies", function () {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), clientRule(1), clientRule(2)]);

        $this->actingAs($user)
            ->putJson("/api/client/servers/{$server->uuid}/firewall/rules/2/move", ['position' => 0])
            ->assertNoContent();

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/firewall/rules/2')
            && $request['moveto'] === 1);
    });

    it('puts a new rule below the policies', function () {
        [$user, , $server] = createServerModel();
        fakePolicyHttp([groupRow(0, 'convoy-p1'), groupRow(1, 'convoy-p2')]);

        $this->actingAs($user)
            ->postJson("/api/client/servers/{$server->uuid}/firewall/rules", [
                'direction' => 'in', 'action' => 'ACCEPT', 'enabled' => true, 'protocol' => 'tcp', 'destination_port' => '443', 'position' => 0,
            ])
            ->assertNoContent();

        // Created at the top, then moved past the two policy rows.
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/firewall/rules/0')
            && $request['moveto'] === 3);
    });
});

describe('the client policies list', function () {
    it('lists the policies covering the server, without exempt ones', function () {
        [$user, , $server] = createServerModel();
        $shown = FirewallPolicy::factory()->create(['client_note' => 'Open a ticket to send mail.']);
        $exempt = FirewallPolicy::factory()->create(['name' => 'Exempt']);
        $exempt->servers()->attach($server->id, ['is_exempt' => true]);
        FirewallPolicy::factory()->create(['is_enabled' => false]);

        $this->actingAs($user)
            ->getJson("/api/client/servers/{$server->uuid}/firewall/policies")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $shown->uuid)
            ->assertJsonPath('data.0.note', 'Open a ticket to send mail.')
            ->assertJsonPath('data.0.rules.0.destinationPort', '25,465,587')
            ->assertJsonPath('data.0.isOn', true);
    });

    it("can't turn off a policy the admin locked", function () {
        [$user, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();

        $this->actingAs($user)
            ->putJson("/api/client/servers/{$server->uuid}/firewall/policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertForbidden();
    });

    it('turns off a policy the admin allowed', function () {
        Bus::fake();
        [$user, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create(['clients_can_disable' => true]);

        $this->actingAs($user)
            ->putJson("/api/client/servers/{$server->uuid}/firewall/policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.isOn', false);

        expect(FirewallPolicy::appliedTo($server->fresh())->count())->toBe(0);
        Bus::assertDispatched(SyncServerFirewallPoliciesJob::class);
    });

    it('hides a policy for other nodes', function () {
        [$user, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->forTags(['ams'])->create(['clients_can_disable' => true]);

        $this->actingAs($user)
            ->putJson("/api/client/servers/{$server->uuid}/firewall/policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertNotFound();
    });
});

describe('the admin API', function () {
    it('creates a policy and queues its sync', function () {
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
            ->assertJsonPath('data.rules.0.isEnabled', true)
            ->assertJsonPath('data.exemptServers.0.uuid', $server->uuid);

        Bus::assertDispatched(SyncFirewallPolicyJob::class);
    });

    it('refuses a rule with a macro and a port', function () {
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

    it('takes the policy off its servers when deleted', function () {
        [, , $server] = createServerModel();
        $policy = FirewallPolicy::factory()->create();
        $group = $policy->groupName();

        fakePolicyHttp([groupRow(0, $group), clientRule(1)], [$group]);

        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/firewall-policies/{$policy->uuid}")
            ->assertNoContent();

        Queue::assertPushed(SyncFirewallPolicyJob::class, function (SyncFirewallPolicyJob $job) {
            $job->handle(app(FirewallPolicyService::class));

            return true;
        });

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/firewall/rules/0'));
    });
});
