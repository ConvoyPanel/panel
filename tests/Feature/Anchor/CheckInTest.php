<?php

use App\Jobs\Node\CheckInAnchorJob;
use App\Jobs\Node\RefreshAnchorLivenessJob;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Api\JWTService;
use App\Settings\AnchorSettings;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Jobs\JobQueue;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * A panel that got a new address: how the nodes hear of it, and what the
 * node's page says about one that doesn't.
 */

beforeEach(function (): void {
    Cache::flush();
    app(AnchorSettings::class)->fill(['panel_url' => 'https://new.example.com'])->save();

    $this->node = Node::factory()->withAgent()->create([
        'name' => 'pve1',
        'fqdn' => 'pve-01.example.com',
        'agent_public_url' => null,
        'agent_capabilities' => [
            AnchorProtocol::REMOTE_CONFIG_CAPABILITY,
            AnchorProtocol::TLS_CAPABILITY,
            AnchorProtocol::CHECK_IN_CAPABILITY,
        ],
        // The panel reaches it, which keeps it online. It just doesn't call anymore.
        'agent_last_seen_at' => now(),
        'agent_last_heartbeat_at' => now()->subMinutes(9),
        'agent_heartbeat_url' => 'https://old.example.com',
        'agent_config_revision' => 'before-the-move',
    ]);
});

function agentToPanel(Node $node): array
{
    return collect(test()->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/connectivity")
        ->assertOk()
        ->json('data.rows'))->firstWhere('path', 'agent_to_panel');
}

/** Answers a check-in, and the check of the path to the agent. */
function fakeCheckIn(array $body, int $status = 200): void
{
    Http::fake([
        '*/api/v1/panel/check-in' => Http::response($body, $status),
        '*/api/v1/info' => Http::response(['mode' => 'agent']),
    ]);
}

function runCheckIns(): void
{
    Queue::assertPushedOn(JobQueue::SYNC, CheckInAnchorJob::class);
    Queue::pushed(CheckInAnchorJob::class)->each(fn (CheckInAnchorJob $job) => app()->call([$job, 'handle']));
}

function checkInRequests(): array
{
    return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/panel/check-in'))
        ->map(fn (array $pair) => $pair[0])
        ->values()
        ->all();
}

it('records when an agent calls, and at which address', function (): void {
    $this->withToken($this->node->anchorUuid().'.'.$this->node->anchorSecret())
        ->postJson('https://panel-ops.example.com/api/anchor/heartbeat', [
            'version' => '0.3.0',
            'mode' => 'agent',
            'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
            'capabilities' => $this->node->anchorCapabilities(),
            'config' => ['revision' => 'x', 'error' => ['revision' => 'y', 'message' => 'no route', 'retrying' => true]],
        ])->assertOk();

    expect($this->node->refresh())
        ->agent_heartbeat_url->toBe('https://panel-ops.example.com')
        ->agent_last_heartbeat_at->isAfter(now()->subMinute())->toBeTrue()
        ->agent_config_error->toMatchArray(['message' => 'no route', 'retrying' => true]);
});

it('does not take an answer to the panel for a call from the agent', function (): void {
    Http::fake(['*/api/v1/info' => Http::response([
        'version' => '0.3.0',
        'mode' => 'agent',
        'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
        'capabilities' => [],
    ])]);
    $this->node->update(['agent_last_seen_at' => now()->subHour()]);

    $this->artisan('anchors:poll')->assertSuccessful();
    Queue::pushed(RefreshAnchorLivenessJob::class)->each(fn (RefreshAnchorLivenessJob $job) => app()->call([$job, 'handle']));

    expect($this->node->refresh())
        ->agent_last_seen_at->isAfter(now()->subMinute())->toBeTrue()
        ->agent_last_heartbeat_at->isBefore(now()->subMinutes(8))->toBeTrue();
});

it('tells an agent and a relay that went silent the new address', function (): void {
    fakeCheckIn(['config' => ['revision' => 'x', 'error' => null], 'restarting' => false]);
    $relay = Relay::factory()->enrolled()->create([
        'public_url' => 'https://relay.example.com',
        'capabilities' => [AnchorProtocol::CHECK_IN_CAPABILITY],
        'last_heartbeat_at' => now()->subMinutes(3),
    ]);
    // Neither of these: one calls in, one has an Anchor that can't be asked.
    Node::factory()->withAgent()->create([
        'agent_last_heartbeat_at' => now(),
        'agent_capabilities' => [AnchorProtocol::CHECK_IN_CAPABILITY],
    ]);
    Node::factory()->withAgent()->create([
        'agent_last_heartbeat_at' => now()->subHour(),
        'agent_capabilities' => [AnchorProtocol::REMOTE_CONFIG_CAPABILITY],
    ]);

    $this->artisan('anchors:check-in')->assertSuccessful();
    // They are left alone for a few minutes after that.
    $this->artisan('anchors:check-in')->assertSuccessful();
    runCheckIns();

    $requests = collect(checkInRequests());
    $claims = app(JWTService::class)
        ->decode($this->node->anchorSecret(), substr($requests[0]->header('Authorization')[0], 7))
        ->claims();

    expect($requests->map->url()->all())->toBe([
        'https://pve-01.example.com:2115/api/v1/panel/check-in',
        'https://relay.example.com/api/v1/panel/check-in',
    ])
        ->and($claims->get('check_in'))->toBe(['panel_url' => 'https://new.example.com/'])
        ->and($claims->get('aud'))->toBe([$this->node->anchorUuid()]);
});

it('says which address a silent agent calls, why, and what to run', function (): void {
    fakeCheckIn(['error' => 'could not resolve new.example.com'], 502);

    $this->artisan('anchors:check-in')->assertSuccessful();
    runCheckIns();

    expect(agentToPanel($this->node))->toMatchArray([
        'state' => 'failed',
        'address' => 'https://new.example.com',
        'detail' => 'This node still calls https://old.example.com, and was last heard from 9 minutes ago. Run this on it:',
        'reason' => 'could not resolve new.example.com',
        'command' => <<<'SH'
            sed -i 's|^panel_url = .*|panel_url = "https://new.example.com/"|' /etc/anchor/anchor.toml && systemctl restart anchor
            SH,
        'can_retry' => true,
    ]);
});

it('has nothing to run for an agent that has the address and does not get there', function (): void {
    fakeCheckIn([]);
    $this->node->update([
        'agent_config_revision' => $this->node->anchorSettingsRevision(),
        // As the request looked behind a proxy of the admin's.
        'agent_heartbeat_url' => 'http://10.0.0.2',
    ]);

    expect(agentToPanel($this->node))->toMatchArray([
        'state' => 'failed',
        'detail' => 'The agent no longer reaches the panel at this address. It was last heard from 9 minutes ago.',
        'command' => null,
    ]);
});

it('tries refused settings again on request', function (bool $canCheckIn, ?bool $isRetrying, bool $isResent): void {
    fakeCheckIn(['config' => ['revision' => 'x', 'error' => null], 'restarting' => false]);
    $this->node->update([
        'agent_last_heartbeat_at' => now(),
        'agent_capabilities' => [
            AnchorProtocol::REMOTE_CONFIG_CAPABILITY,
            AnchorProtocol::TLS_CAPABILITY,
            ...($canCheckIn ? [AnchorProtocol::CHECK_IN_CAPABILITY] : []),
        ],
        'agent_config_error' => array_filter([
            'revision' => $revision = $this->node->anchorSettingsRevision(),
            'message' => 'the panel did not answer',
            'retrying' => $isRetrying,
        ], fn ($value) => $value !== null),
    ]);
    expect(agentToPanel($this->node)['can_retry'])->toBeTrue();

    $this->actingAs(admin())->postJson("/api/admin/nodes/{$this->node->id}/connectivity/retry")->assertSuccessful();

    expect($this->node->refresh()->anchorSettingsRevision() !== $revision)->toBe($isResent)
        ->and(checkInRequests())->toHaveCount($canCheckIn ? 1 : 0);
})->with([
    // Refused once, refused for good, until the revision changes.
    'an older Anchor' => [false, null, true],
    'refused for good' => [true, false, true],
    'one that tries again by itself' => [true, true, false],
]);

it('says so when the agent cannot be asked', function (): void {
    Http::fake(['*' => Http::failedConnection()]);

    $this->actingAs(admin())
        ->postJson("/api/admin/nodes/{$this->node->id}/connectivity/retry")
        ->assertServiceUnavailable()
        ->assertJsonPath('code', 'anchor_unreachable');
});
