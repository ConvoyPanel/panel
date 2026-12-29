<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The rules Proxmox is pretending to hold for these tests. Position is the
 * rule's identity, so the fixture is ordered and its indices matter.
 */
function fakeFirewallRules(): array
{
    return [
        [
            'pos' => 0,
            'type' => 'in',
            'action' => 'ACCEPT',
            'enable' => 1,
            'proto' => 'tcp',
            'dport' => '22',
            'source' => '+trusted',
            'comment' => 'SSH from office',
        ],
        [
            'pos' => 1,
            'type' => 'out',
            'action' => 'REJECT',
            'enable' => 0,
            'proto' => 'tcp',
            'dport' => '25',
        ],
    ];
}

function fakeFirewallHttp(array $overrides = []): void
{
    // Union rather than array_merge: overrides must both win on a duplicate
    // pattern and stay ahead of the '*' catch-all, which Http::fake would
    // otherwise match first.
    Http::fake($overrides + [
        '*/firewall/rules' => Http::response(['data' => fakeFirewallRules()], 200),
        '*/firewall/options' => Http::response(['data' => [
            'enable' => 1,
            'ipfilter' => 1,
            'policy_in' => 'DROP',
            'policy_out' => 'ACCEPT',
            'log_level_in' => 'info',
        ]], 200),
        '*/firewall/refs' => Http::response(['data' => [
            ['type' => 'ipset', 'name' => 'trusted', 'ref' => '+trusted', 'scope' => 'dc'],
        ]], 200),
        '*/cluster/firewall/macros' => Http::response(['data' => [
            ['macro' => 'SSH', 'descr' => 'Secure Shell traffic'],
        ]], 200),
        // Trailing wildcard: this one is always called with a query string.
        '*/firewall/log*' => Http::response(['data' => [
            ['n' => 1, 't' => '103 6 tap103i0-IN 16/Aug/2026:09:14:22 -0400 policy DROP: IN=fwbr103i0 OUT=fwbr103i0 SRC=45.83.64.12 DST=10.0.10.24 LEN=60 TTL=51 PROTO=TCP SPT=51422 DPT=22 SYN'],
        ]], 200),
        '*' => Http::response(['data' => null], 200),
    ]);
}

function testListFirewallRules(
    bool $useSecondUser = false,
    bool $secondUserIsAdmin = false,
): Closure {
    return function () use ($useSecondUser, $secondUserIsAdmin): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        if ($useSecondUser) {
            $user = User::factory()->create(['is_root_admin' => $secondUserIsAdmin]);
        }

        $response = $this->actingAs($user)->getJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules",
        );

        if ($useSecondUser && ! $secondUserIsAdmin) {
            $response->assertNotFound();

            return;
        }

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.direction', 'in')
            ->assertJsonPath('data.0.action', 'ACCEPT')
            ->assertJsonPath('data.0.destination_port', '22')
            ->assertJsonPath('data.0.source_address', '+trusted')
            // Rule-level `enable` is an integer on the wire and a bool here.
            ->assertJsonPath('data.0.is_enabled', true)
            ->assertJsonPath('data.1.is_enabled', false);
    };
}

function testCreateFirewallRule(
    bool $useSecondUser = false,
    bool $secondUserIsAdmin = false,
): Closure {
    return function () use ($useSecondUser, $secondUserIsAdmin): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        if ($useSecondUser) {
            $user = User::factory()->create(['is_root_admin' => $secondUserIsAdmin]);
        }

        $response = $this->actingAs($user)->postJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules",
            [
                'direction' => 'in',
                'action' => 'ACCEPT',
                'is_enabled' => true,
                'protocol' => 'tcp',
                'destination_port' => '443',
                'comment' => 'Public web',
            ],
        );

        if ($useSecondUser && ! $secondUserIsAdmin) {
            $response->assertNotFound();

            return;
        }

        $response->assertNoContent();

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/firewall/rules') || $request->method() !== 'POST') {
                return false;
            }

            return $request['type'] === 'in'
                && $request['action'] === 'ACCEPT'
                && $request['proto'] === 'tcp'
                && $request['dport'] === '443'
                // Off until it's in place, and sent as an integer, never a boolean.
                && $request['enable'] === 0;
        });

        // Proxmox always prepends, so the rule is moved to the end afterwards.
        // The fixture holds two rules, so the new one should end up at index 2
        // -- and `moveto` counts slots BEFORE the move, hence 3.
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/firewall/rules/0')
            && ($request['moveto'] ?? null) === 3);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/firewall/rules/2')
            && ($request['enable'] ?? null) === 1
            && $request['comment'] === 'Public web');
    };
}

function testDeleteFirewallRule(
    bool $useSecondUser = false,
    bool $secondUserIsAdmin = false,
): Closure {
    return function () use ($useSecondUser, $secondUserIsAdmin): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        if ($useSecondUser) {
            $user = User::factory()->create(['is_root_admin' => $secondUserIsAdmin]);
        }

        $response = $this->actingAs($user)->deleteJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules/1",
        );

        if ($useSecondUser && ! $secondUserIsAdmin) {
            $response->assertNotFound();

            return;
        }

        $response->assertNoContent();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/firewall/rules/1'));
    };
}

it('can list firewall rules', testListFirewallRules());
it('can create a firewall rule', testCreateFirewallRule());
it('can delete a firewall rule', testDeleteFirewallRule());

describe('admin', function (): void {
    it('can list firewall rules', testListFirewallRules(true, true));
    it('can create a firewall rule', testCreateFirewallRule(true, true));
    it('can delete a firewall rule', testDeleteFirewallRule(true, true));
});

describe('unauthorized users', function (): void {
    it("can't list firewall rules", testListFirewallRules(true));
    it("can't create a firewall rule", testCreateFirewallRule(true));
    it("can't delete a firewall rule", testDeleteFirewallRule(true));
});

describe('rules', function (): void {
    it('names dropped fields in the delete list rather than omitting them', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        // Rule 0 has a comment and a source; this update keeps neither.
        $response = $this->actingAs($user)->putJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules/0",
            [
                'direction' => 'in',
                'action' => 'ACCEPT',
                'is_enabled' => true,
                'protocol' => 'tcp',
                'destination_port' => '22',
            ],
        );

        $response->assertNoContent();

        Http::assertSent(function ($request) {
            if ($request->method() !== 'PUT' || ! str_contains($request->url(), '/firewall/rules/0')) {
                return false;
            }

            $deleted = explode(',', $request['delete'] ?? '');

            return in_array('comment', $deleted, true)
                && in_array('source', $deleted, true);
        });
    });

    it('moves a rule without sending any other field', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->putJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules/1/move",
            ['position' => 0],
        )->assertNoContent();

        Http::assertSent(function ($request) {
            if ($request->method() !== 'PUT' || ! str_contains($request->url(), '/firewall/rules/1')) {
                return false;
            }

            // Proxmox ignores everything else when moveto is present, so
            // sending anything alongside it would silently do nothing.
            return $request['moveto'] === 0 && count($request->data()) === 1;
        });
    });

    it('offsets a downward move to account for the rule leaving its own slot', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        // Rule 0 to the bottom of a two-rule set: the user means index 1, but
        // `moveto` is read against the list before the rule is lifted out.
        $this->actingAs($user)->putJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules/0/move",
            ['position' => 1],
        )->assertNoContent();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/firewall/rules/0')
            && $request['moveto'] === 2);
    });

    it('404s on a position that does not exist', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->deleteJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules/99",
        )->assertNotFound();
    });

    it('rejects a macro combined with a protocol', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->postJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules",
            [
                'direction' => 'in',
                'action' => 'ACCEPT',
                'is_enabled' => true,
                'macro' => 'SSH',
                'protocol' => 'tcp',
            ],
        )->assertJsonValidationErrorFor('macro');
    });

    it('rejects an icmp type on a non-icmp rule', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->postJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules",
            [
                'direction' => 'in',
                'action' => 'ACCEPT',
                'is_enabled' => true,
                'protocol' => 'tcp',
                'icmp_type' => 'echo-request',
            ],
        )->assertJsonValidationErrorFor('icmp_type');
    });
});

describe('options', function (): void {
    it('applies Proxmox defaults to options the response omits', function (): void {
        fakeFirewallHttp([
            // A firewall that has never been configured returns almost nothing.
            '*/firewall/options' => Http::response(['data' => ['enable' => 1]], 200),
        ]);

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->getJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/options",
        )
            ->assertOk()
            // Absent is Proxmox's default for a guest: DROP inbound, ACCEPT outbound.
            ->assertJsonPath('data.inbound_policy', 'DROP')
            ->assertJsonPath('data.outbound_policy', 'ACCEPT')
            ->assertJsonPath('data.inbound_log_level', 'nolog')
            ->assertJsonPath('data.has_ip_filter', false);
    });

    it('says whether the node enforces the firewall', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->getJson("/api/client/v1/servers/{$server->uuid}/firewall/options")
            ->assertOk()
            ->assertJsonPath('data.is_enforced', null);

        $cluster = Cluster::factory()->standalone()->create(['firewall_enforced' => false]);
        $server->node->forceFill(['cluster_id' => $cluster->id])->save();

        $this->actingAs($user)->getJson("/api/client/v1/servers/{$server->uuid}/firewall/options")
            ->assertJsonPath('data.is_enforced', false);
    });

    it('never writes the Convoy-managed options', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->putJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/options",
            [
                'inbound_policy' => 'DROP',
                'outbound_policy' => 'ACCEPT',
                'inbound_log_level' => 'info',
                'outbound_log_level' => 'nolog',
                // Both are platform guarantees; a user must not be able to
                // turn the firewall or the anti-spoof filter off from here.
                'enable' => false,
                'ipfilter' => false,
            ],
        )->assertOk();

        Http::assertSent(function ($request) {
            if ($request->method() !== 'PUT' || ! str_contains($request->url(), '/firewall/options')) {
                return false;
            }

            return $request['policy_in'] === 'DROP'
                && ! array_key_exists('enable', $request->data())
                && ! array_key_exists('ipfilter', $request->data());
        });
    });
});

describe('the activity of options', function (): void {
    $save = function (object $test, array $before, array $after): Server {
        fakeFirewallHttp([
            '*/firewall/options' => Http::sequence()
                ->push(['data' => $before], 200)
                ->push(['data' => null], 200)
                ->push(['data' => $after], 200),
        ]);

        [$user, $_, $server] = createServerModel();

        $test->actingAs($user)->putJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/options",
            [
                'inbound_policy' => 'DROP',
                'outbound_policy' => 'ACCEPT',
                'inbound_log_level' => 'info',
                'outbound_log_level' => 'nolog',
            ],
        )->assertOk();

        return $server;
    };
    $saved = ['policy_in' => 'DROP', 'policy_out' => 'ACCEPT', 'log_level_in' => 'info', 'log_level_out' => 'nolog'];

    it('records a change', function () use ($save, $saved): void {
        $save($this, ['policy_in' => 'ACCEPT'] + $saved, $saved);

        expect(AuditLog::query()->where('event', AuditEvent::SERVER_FIREWALL_OPTIONS_UPDATED)->count())->toBe(1);
    });

    // Proxmox leaves out what has its default, which is what gets saved here.
    it('leaves out a save that changed nothing', function () use ($save, $saved): void {
        $save($this, ['log_level_in' => 'info'], $saved);

        expect(AuditLog::query()->where('event', AuditEvent::SERVER_FIREWALL_OPTIONS_UPDATED)->count())->toBe(0);
    });
});

describe('rule concurrency', function (): void {
    it('sends the digest on a delete so a stale position cannot hit the wrong rule', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->deleteJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules/0",
            ['digest' => 'ruleset-v1'],
        )->assertNoContent();

        // In the query string, not the body: Proxmox rejects a DELETE that
        // carries content at all.
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/firewall/rules/0')
            && str_contains($request->url(), 'digest=ruleset-v1')
            && $request->data() === []);
    });

    it('turns a rejected stale delete into a conflict', function (): void {
        fakeFirewallHttp([
            // The GET that resolves the position succeeds; the DELETE does not.
            '*/firewall/rules/*' => Http::response(
                ['data' => null, 'errors' => 'detected modified configuration - file changed by other user'],
                500,
            ),
        ]);

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->deleteJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/rules/0",
            ['digest' => 'ruleset-v1'],
        )->assertStatus(409);
    });
});

describe('options concurrency', function (): void {
    it('round-trips the digest so a stale edit is rejected', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->putJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/options",
            [
                'inbound_policy' => 'DROP',
                'outbound_policy' => 'ACCEPT',
                'inbound_log_level' => 'nolog',
                'outbound_log_level' => 'nolog',
                'digest' => 'abc123',
            ],
        )->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/firewall/options')
            && $request['digest'] === 'abc123');
    });

    it('reports a digest mismatch as a conflict rather than a raw Proxmox error', function (): void {
        fakeFirewallHttp([
            // The options are read before they're written, and the write is
            // refused; the read-back after it never happens.
            '*/firewall/options' => Http::sequence()
                ->push(['data' => ['enable' => 1, 'digest' => 'def456']], 200)
                ->push(['data' => null, 'errors' => 'detected modified configuration - file changed by other user'], 500)
                ->push(['data' => ['enable' => 1, 'digest' => 'def456']], 200),
        ]);

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->putJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/options",
            [
                'inbound_policy' => 'DROP',
                'outbound_policy' => 'ACCEPT',
                'inbound_log_level' => 'nolog',
                'outbound_log_level' => 'nolog',
                'digest' => 'abc123',
            ],
        )->assertStatus(409);
    });
});

describe('log', function (): void {
    it('drops the sentinel Proxmox returns instead of an empty list', function (): void {
        // A firewall with logging off answers with one line reading
        // "no content" -- rendering that verbatim would look like an entry.
        fakeFirewallHttp([
            '*/firewall/log*' => Http::response(
                ['data' => [['n' => 1, 't' => 'no content']]],
                200,
            ),
        ]);

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->getJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/log",
        )
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });

    it('pages from the newest line', function (): void {
        // Proxmox counts from the oldest one.
        $lines = array_map(fn (int $n) => ['n' => $n, 't' => "line {$n}"], range(1, 7));

        fakeFirewallHttp([
            '*/firewall/log*' => fn (Request $request) => Http::response([
                'total' => count($lines),
                'data' => array_slice($lines, (int) $request['start'], (int) $request['limit']),
            ], 200),
        ]);

        [$user, $_, $server] = createServerModel();

        $raw = fn (int $start, int $limit) => $this->actingAs($user)->getJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/log?start={$start}&limit={$limit}",
        )->assertOk()->json('data.*.raw');

        expect($raw(0, 3))->toBe(['line 7', 'line 6', 'line 5'])
            ->and($raw(3, 3))->toBe(['line 4', 'line 3', 'line 2'])
            ->and($raw(6, 3))->toBe(['line 1'])
            ->and($raw(9, 3))->toBe([])
            ->and($raw(0, 50))->toHaveCount(7);
    });

    it('parses a raw iptables line into readable fields', function (): void {
        fakeFirewallHttp();

        [$user, $_, $server] = createServerModel();

        $this->actingAs($user)->getJson(
            "/api/client/v1/servers/{$server->uuid}/firewall/log",
        )
            ->assertOk()
            ->assertJsonPath('data.0.action', 'DROP')
            ->assertJsonPath('data.0.direction', 'in')
            ->assertJsonPath('data.0.source_address', '45.83.64.12')
            ->assertJsonPath('data.0.destination_address', '10.0.10.24')
            ->assertJsonPath('data.0.destination_port', 22)
            ->assertJsonPath('data.0.protocol', 'tcp');
    });
});
