<?php

use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Events\Node\NodeCameBack;
use App\Exceptions\Proxmox\NodeDownException;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Models\User;
use App\Services\Nodes\NodeConnectionTestService;
use App\Services\Nodes\NodeReachability;
use App\Services\Nodes\NodeStatusPollService;
use App\Services\Proxmox\Node\ProxmoxStatusClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

const REFUSED = 'cURL error 7: Failed to connect to 192.0.2.1 port 2115 after 3 ms: Could not connect to server';
const TOO_SLOW = 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received';
const NOT_UP = 'cURL error 28: Failed to connect to 192.0.2.1 port 2115 after 5001 ms: Timeout was reached';

beforeEach(function (): void {
    Cache::flush();

    $this->node = Node::factory()->create();
    $this->reachability = app(NodeReachability::class);

    // What the node does with a call: a connection error's message, or an answer.
    $this->outcome = REFUSED;
    $this->answer = null;
    Http::fake(function (Request $request) {
        return match (true) {
            $this->answer !== null => ($this->answer)(),
            is_string($this->outcome) => Create::rejectionFor(new ConnectException($this->outcome, $request->toPsrRequest())),
            default => Http::response($this->outcome),
        };
    });

    $this->call = function (?Node $node = null) {
        try {
            ($node ?? $this->node)->anchorHttp()->get('https://node.example.com/api/v1/info');
        } catch (ConnectionException $exception) {
            return $exception;
        }

        return null;
    };
});

it('fails at once after two failed connections in a row', function (): void {
    $this->reachability->failFast();

    expect(($this->call)())->toBeInstanceOf(ConnectionException::class)
        ->and($this->reachability->isDown($this->node))->toBeFalse();
    ($this->call)();
    expect($this->reachability->isDown($this->node))->toBeTrue();
    Http::assertSentCount(2);

    $refused = ($this->call)();

    expect($refused)->toBeInstanceOf(NodeDownException::class)
        ->and($refused->connectionError)->toBe(ConnectionErrorCode::fromException(new Exception(REFUSED)))
        ->and($refused->getMessage())->toContain('Could not connect to server');
    Http::assertSentCount(2);
});

it('counts a connection that never came up, and not a call that took too long', function (): void {
    $this->outcome = TOO_SLOW;
    foreach (range(1, 5) as $_) {
        ($this->call)();
    }
    expect($this->reachability->isDown($this->node))->toBeFalse();

    $this->outcome = NOT_UP;
    ($this->call)();
    ($this->call)();
    expect($this->reachability->isDown($this->node))->toBeTrue();
});

it('goes by when the transfer started, if cURL says', function (float $started, bool $failed): void {
    $request = new GuzzleHttp\Psr7\Request('GET', 'https://node.example.com');

    // A probe whose timeout is as short as its connect timeout gets the same words either way.
    $exception = new ConnectException(TOO_SLOW, $request, null, ['errno' => 28, 'pretransfer_time' => $started]);

    expect(NodeReachability::isFailedConnection(new ConnectionException(TOO_SLOW, 0, $exception)))->toBe($failed);
})->with([[0.0, true], [0.04, false]]);

it('starts counting again after any answer', function (): void {
    ($this->call)();
    $this->outcome = ['mode' => 'agent'];
    ($this->call)();
    $this->outcome = REFUSED;
    ($this->call)();

    expect($this->reachability->isDown($this->node))->toBeFalse();
});

it('lets one call through now and then, and an answer ends it', function (): void {
    $this->reachability->failFast();
    ($this->call)();
    ($this->call)();

    $this->travel(NodeReachability::RETRY_SECONDS + 1)->seconds();
    $this->outcome = ['mode' => 'agent'];
    Queue::assertNothingPushed();

    expect(($this->call)())->toBeNull()
        ->and($this->reachability->isDown($this->node))->toBeFalse()
        ->and(($this->call)())->toBeNull();

    // The status the panel shows follows right away.
    Queue::assertPushed(PollNodeStatusJob::class, 1);
});

it('leaves queued jobs to their own retries', function (): void {
    ($this->call)();
    ($this->call)();

    expect(($this->call)())->not->toBeInstanceOf(NodeDownException::class);
    Http::assertSentCount(3);
});

it('still checks a node that is down when asked to', function (): void {
    $this->reachability->failFast();
    ($this->call)();
    ($this->call)();

    $result = app(NodeConnectionTestService::class)->handle($this->node);

    expect($result->success)->toBeFalse();
    Http::assertSentCount(3);
});

it('keeps one node apart from another, and from an address it no longer has', function (): void {
    ($this->call)();
    ($this->call)();

    expect($this->reachability->isDown(Node::factory()->create()))->toBeFalse();

    $this->node->update(['agent_public_url' => 'https://elsewhere.example.com']);
    expect($this->reachability->isDown($this->node))->toBeFalse();
});

it('remembers nothing about a node that was never saved', function (): void {
    $draft = $this->node->replicate();
    ($this->call)($draft);
    ($this->call)($draft);

    expect($this->reachability->isDown($draft))->toBeFalse();
});

it('takes no node for down when the cache is out', function (): void {
    $this->reachability->failFast();
    ($this->call)();
    ($this->call)();

    Cache::shouldReceive('get', 'add', 'put', 'forget', 'increment')->andThrow(new RedisException('gone'));

    expect($this->reachability->isDown($this->node))->toBeFalse()
        ->and(($this->call)())->not->toBeInstanceOf(NodeDownException::class);

    $this->outcome = ['mode' => 'agent'];
    expect(($this->call)())->toBeNull();
});

it('answers a web request about a node that is down without calling it', function (): void {
    [, $node, $server] = createServerModel();
    ($this->call)($node);
    ($this->call)($node);
    Http::assertSentCount(2);

    $this->actingAs(admin())
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertStatus(503)
        ->assertJson(['code' => 'node_unreachable', 'message' => "Convoy couldn't reach the server's node."]);

    Http::assertSentCount(2);
});

it('logs a node going down once and coming back once', function (): void {
    Event::fake([NodeCameBack::class]);
    Log::spy();
    $service = app(NodeStatusPollService::class);

    foreach (range(1, 3) as $_) {
        $service->handle($this->node->refresh());
    }
    Log::shouldHaveReceived('warning')->once();
    expect($this->node->refresh()->status)->toBe(NodeStatus::UNREACHABLE)
        ->and($this->reachability->isDown($this->node))->toBeTrue();
    Event::assertNotDispatched(NodeCameBack::class);

    $this->outcome = ['data' => []];
    $service->handle($this->node->refresh());
    $service->handle($this->node->refresh());

    Log::shouldHaveReceived('info')->once();
    expect($this->reachability->isDown($this->node))->toBeFalse();
    Event::assertDispatchedTimes(NodeCameBack::class, 1);
    Event::assertDispatched(NodeCameBack::class, fn (NodeCameBack $event) => $event->node->is($this->node));
});

it('holds a node whose Proxmox never answers until a poll gets through', function (): void {
    $service = app(NodeStatusPollService::class);
    $this->outcome = TOO_SLOW;

    $service->handle($this->node->refresh());
    expect($this->reachability->isDown($this->node))->toBeFalse();
    $service->handle($this->node->refresh());
    expect($this->reachability->isDown($this->node))->toBeTrue();

    // Anchor answers for itself all along.
    $this->outcome = ['mode' => 'agent'];
    ($this->call)();
    expect($this->reachability->isDown($this->node))->toBeTrue();

    $this->outcome = ['data' => []];
    $service->handle($this->node->refresh());
    expect($this->reachability->isDown($this->node))->toBeFalse();
});

it('drops scheduled work for a node that is down, and ends it quietly when it goes down midway', function (): void {
    $middleware = new SkipIfNodeIsDown($this->node);
    $ran = 0;
    $job = function () use (&$ran): void {
        $ran++;
        app(ProxmoxStatusClient::class)->setNode($this->node)->getStatus();
    };

    $middleware->handle(new stdClass, $job);
    $middleware->handle(new stdClass, $job);
    $middleware->handle(new stdClass, $job);
    expect($ran)->toBe(2);

    Cache::flush();
    $this->node->forceFill(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()])->save();
    $middleware->handle(new stdClass, $job);
    expect($ran)->toBe(2);

    // A check that old says nothing about now.
    $this->travel(Node::STATUS_TTL_MINUTES + 1)->minutes();
    $middleware->handle(new stdClass, $job);
    expect($ran)->toBe(3);
});

it('asks a node that is down when an admin says so, and notices that it is back', function (): void {
    $this->node->update(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now(), 'status_message' => REFUSED]);
    $this->reachability->markDown($this->node, ConnectionErrorCode::CONNECTION_REFUSED, REFUSED);
    $status = fn (string $query = '') => $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->getJson("/api/admin/nodes/{$this->node->id}/status{$query}");

    // The page itself lives off what is known.
    $status()->assertServiceUnavailable()->assertJsonPath('code', 'connection_refused');
    Http::assertNothingSent();

    $status('?check=1')->assertServiceUnavailable();
    Http::assertSentCount(1);
    Queue::assertNotPushed(PollNodeStatusJob::class);

    $this->outcome = ['data' => [
        'current-kernel' => ['version' => '#1', 'release' => '6.14.8-2-pve', 'sysname' => 'Linux', 'machine' => 'x86_64'],
        'cpuinfo' => ['cpus' => 32, 'sockets' => 1, 'cores' => 16, 'model' => 'AMD EPYC', 'flags' => 'fpu'],
        'cpu' => 0.1,
        'loadavg' => ['0.50', '0.75', '1.00'],
        'memory' => ['used' => 1, 'free' => 1, 'available' => 1, 'total' => 2],
        'swap' => ['used' => 0, 'free' => 1, 'total' => 1],
        'rootfs' => ['used' => 1, 'free' => 1, 'avail' => 1, 'total' => 2],
        'boot-info' => ['mode' => 'efi', 'secureboot' => true],
        'pveversion' => 'pve-manager/9.2.2',
        'uptime' => 60,
    ]];
    $status('?check=1')->assertOk();
    Queue::assertPushed(PollNodeStatusJob::class);
});

it('describes the connections of a node that is down without waiting for it', function (): void {
    ($this->call)();
    ($this->call)();
    $this->reachability->failFast();

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->getJson("/api/admin/nodes/{$this->node->id}/connectivity")
        ->assertOk()
        ->assertJsonPath('data.rows.1.state', 'failed');
    Http::assertSentCount(2);
});

it('takes the first call that gets through for the end of an outage the poll saw', function (): void {
    $service = app(NodeStatusPollService::class);
    $service->handle($this->node->refresh());
    $service->handle($this->node->refresh());
    expect($this->reachability->isDown($this->node))->toBeTrue();

    // Actions used to be refused until the next poll.
    Queue::fake([PollNodeStatusJob::class]);
    $this->reachability->failFast();
    $this->outcome = ['mode' => 'agent'];
    $this->travel(NodeReachability::RETRY_SECONDS + 1)->seconds();

    expect(($this->call)())->toBeNull()
        ->and($this->reachability->isDown($this->node))->toBeFalse();
    Queue::assertPushed(PollNodeStatusJob::class, 1);
});

it('polls at once when Proxmox’s answer says that something changed', function (): void {
    Queue::fake([PollNodeStatusJob::class]);
    $ask = fn () => rescue(fn () => app(ProxmoxStatusClient::class)->setNode($this->node)->getStatus(), report: false);
    $this->node->forceFill(['status' => NodeStatus::ONLINE, 'status_checked_at' => now()])->save();

    // It answers as always.
    $this->outcome = ['data' => []];
    $ask();
    Queue::assertNothingPushed();

    // It doesn't take the token any more. One poll finds out, however many calls ask.
    $this->answer = fn () => Http::response(['data' => null], 401, ['Proxmox-Reason' => 'Authentication failed!']);
    $ask();
    $ask();
    Queue::assertPushed(PollNodeStatusJob::class, 1);

    // It had stopped answering, which only a poll can end, and does again.
    Cache::flush();
    $this->answer = null;
    $this->reachability->markDown($this->node, ConnectionErrorCode::TIMEOUT, 'timed out');
    $ask();
    Queue::assertPushed(PollNodeStatusJob::class, 2);
});

it('says that the node can’t be reached when Proxmox refuses the token', function (): void {
    [, $node, $server] = createServerModel();
    $this->answer = fn () => Http::response(['data' => null], 401, ['Proxmox-Reason' => 'Authentication failed!']);

    $this->actingAs(admin())
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertStatus(503)
        ->assertJson(['code' => 'node_unreachable']);
});

it('reports no error for a node that can’t be connected to, and one for anything else', function (): void {
    Exceptions::fake();
    Log::spy();

    // A job's retries.
    foreach (range(1, 4) as $_) {
        report(($this->call)());
    }
    Exceptions::assertNothingReported();
    Log::shouldHaveReceived('warning')->once();

    report(new ConnectionException('cURL error 7: Failed to connect to images.example.com port 443'));
    Exceptions::assertReportedCount(1);
});
