<?php

use App\Data\Cluster\NodeResourceData;
use App\Data\Cluster\ServerResourceData;
use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\MissedStartCause;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Models\AuditLog;
use App\Models\MissedStart;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Services\Nodes\GuestStateCache;
use App\Services\Nodes\MissedStartService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const RESTARTING_NODE = 'pve';

/** What a poll finds: how long the node has been up, and each server's status. */
function pollFinds(int $uptime, array $states, ?string $haState = null): void
{
    $node = test()->node->refresh();
    $node->forceFill(['last_seen_at' => now(), 'status' => NodeStatus::ONLINE, 'status_checked_at' => now()])->save();

    app(MissedStartService::class)->handle(
        $node,
        NodeResourceData::fromRaw(['node' => RESTARTING_NODE, 'status' => 'online', 'uptime' => $uptime]),
        collect($states)->map(fn (string $status, int $vmid) => ServerResourceData::fromRaw([
            'id' => "qemu/{$vmid}",
            'status' => $status,
            'vmid' => $vmid,
            'node' => RESTARTING_NODE,
            'hastate' => $haState,
        ]))->values(),
    );
}

/** One of the node's tasks as its list has it, where a finished one has its outcome as the status. */
function nodeTask(string $type, DateTimeInterface $start, ?string $outcome = 'OK', string $id = ''): array
{
    return [
        'upid' => "UPID:pve:1:1:1:{$type}:{$id}:root@pam:",
        'node' => RESTARTING_NODE,
        'pid' => 1,
        'pstart' => 1,
        'starttime' => $start->getTimestamp(),
        ...($outcome === null ? [] : ['endtime' => $start->getTimestamp() + 5, 'status' => $outcome]),
        'type' => $type,
        'id' => $id,
        'user' => 'root@pam',
    ];
}

/** The servers the dashboard lists, by name. */
function missedStarts(): array
{
    return app(MissedStartService::class)->list()->toCollection()
        ->flatMap(fn ($group) => $group->servers->toCollection())
        ->keyBy('name')
        ->all();
}

beforeEach(function (): void {
    Cache::flush();
    $this->freezeSecond();

    $this->node = Node::factory()->create(['name' => RESTARTING_NODE, 'display_name' => 'us-west']);
    [$this->web, $this->db] = collect([[101, 'web'], [102, 'db']])->map(fn (array $server) => Server::factory()->create([
        'node_id' => $this->node->id,
        'vmid' => $server[0],
        'name' => $server[1],
        'lifecycle' => ServerLifecycle::READY,
    ]));

    // By type. False is a node that doesn't answer.
    $this->tasks = [];
    $this->onboot = 1;
    Http::fake([
        '*/tasks*' => function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $tasks = $this->tasks[$query['typefilter']] ?? [];

            if ($tasks === false) {
                throw new ConnectionException('timed out');
            }

            return Http::response(['data' => array_values(array_filter($tasks, fn (array $task) => $task['starttime'] >= (int) $query['since']))]);
        },
        '*/config' => fn () => Http::response(['data' => ['smbios1' => 'uuid='.$this->db->smbios_uuid, 'onboot' => $this->onboot]]),
    ]);

    // Up for a day, with both on.
    pollFinds(86400, [101 => 'running', 102 => 'running']);
});

/** The node was off for ten minutes and has been up for two; Proxmox is done starting servers. */
function restartNode(array $states = [101 => 'running', 102 => 'stopped']): void
{
    test()->travel(12)->minutes();
    test()->tasks = ['startall' => test()->tasks['startall'] ?? [nodeTask('startall', now()->subSeconds(90))]] + test()->tasks;

    pollFinds(120, $states);
}

it('lists a server that ran before the restart and is off now, with the reason', function (): void {
    Storage::factory()->create(['name' => 'nas', 'display_name' => 'NAS'])->nodes()->attach($this->node);
    $this->tasks['qmstart'] = [
        nodeTask('qmstart', now()->addMinutes(11), 'OK', '101'),
        nodeTask('qmstart', now()->addMinutes(11), "storage 'nas' is not online", '102'),
    ];
    restartNode();

    $missed = missedStarts();
    $group = app(MissedStartService::class)->list()->toCollection()->sole();

    expect(array_keys($missed))->toBe(['db'])
        ->and($missed['db'])->cause->toBe(MissedStartCause::STORAGE_OFFLINE)->storage->toBe('NAS')->error->toBe("storage 'nas' is not online")
        ->and($missed['db']->ownerName)->toBe($this->db->user->name)
        ->and($group)->nodeName->toBe('us-west')
        ->and($group->restartedAt->getTimestamp())->toBe(now()->subSeconds(120)->getTimestamp());

    $log = AuditLog::query()->where('event', AuditEvent::SERVER_START_MISSED)->sole();
    expect($log->subject->is($this->db))->toBeTrue()
        ->and($log->properties->all())->toBe(['cause' => 'storage_offline']);

    // Nothing was started.
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

it('says why Proxmox did not start it', function (array $tasks, int $onboot, MissedStartCause $cause, ?string $storage): void {
    $this->onboot = $onboot;
    $this->tasks['qmstart'] = array_map(fn (string $outcome) => nodeTask('qmstart', now()->addMinutes(11), $outcome, '102'), $tasks);
    restartNode();

    expect(missedStarts()['db'])->cause->toBe($cause)->storage->toBe($storage);
})->with([
    'an NFS storage that is not mounted' => [["unable to activate storage 'nas' - directory '/mnt/pve/nas' does not exist or is unreachable"], 1, MissedStartCause::STORAGE_OFFLINE, 'nas'],
    'something else' => [['start failed: QEMU exited with code 1'], 1, MissedStartCause::START_FAILED, null],
    'it is not to be started' => [[], 0, MissedStartCause::START_ON_BOOT_OFF, null],
    'no task' => [[], 1, MissedStartCause::UNKNOWN, null],
    'it started and went off' => [['OK'], 1, MissedStartCause::UNKNOWN, null],
]);

it('waits until Proxmox is done starting servers', function (): void {
    $this->tasks['startall'] = [nodeTask('startall', now()->addMinutes(11), null)];
    restartNode();

    expect(missedStarts())->toBe([])
        ->and(MissedStart::query()->pluck('server_id')->all())->toBe([$this->db->id]);

    // It came up in time.
    $this->travel(1)->minutes();
    pollFinds(180, [101 => 'running', 102 => 'running']);

    expect(MissedStart::query()->count())->toBe(0);
});

it('waits longer for a node that does not say whether it is done, and for high availability', function (string $case): void {
    $case === 'silent node' ? $this->tasks = ['startall' => false, 'qmstart' => false] : $this->tasks['startall'] = [nodeTask('startall', now()->addMinutes(11))];
    $haState = $case === 'silent node' ? null : 'started';

    $this->travel(12)->minutes();
    pollFinds(120, [101 => 'running', 102 => 'stopped'], $haState);
    expect(missedStarts())->toBe([]);

    $this->travel(14)->minutes();
    pollFinds(960, [101 => 'running', 102 => 'stopped'], $haState);
    expect(missedStarts())->toHaveKey('db');
})->with(['silent node', 'high availability']);

it('leaves out a server that somebody turned off before', function (): void {
    $this->travel(10)->minutes();
    pollFinds(87000, [101 => 'running', 102 => 'stopped']);
    // The node was then shut down in order: Proxmox stops the servers while it still answers.
    $this->travel(10)->minutes();
    $this->tasks['stopall'] = [nodeTask('stopall', now()->subSeconds(30))];
    pollFinds(87600, [101 => 'stopped', 102 => 'stopped']);

    restartNode([101 => 'stopped', 102 => 'stopped']);

    expect(array_keys(missedStarts()))->toBe(['web']);
});

it('goes by the last poll when the node went down at once', function (): void {
    $this->travel(5)->minutes();
    pollFinds(86700, [101 => 'stopped', 102 => 'running']);
    restartNode([101 => 'stopped', 102 => 'stopped']);

    expect(array_keys(missedStarts()))->toBe(['db']);
});

it('does not take a node that was only away for one that restarted', function (): void {
    $this->travel(30)->minutes();
    pollFinds(86400 + 1800, [101 => 'running', 102 => 'stopped']);

    expect(MissedStart::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('ignores a node that has only just come up', function (): void {
    $this->travel(12)->minutes();
    pollFinds(0, []);
    expect($this->node->fresh()->running_servers)->toBe([$this->web->id => null, $this->db->id => null]);

    // Its uptime is known a little before its servers are.
    $this->tasks['startall'] = [nodeTask('startall', now())];
    pollFinds(20, [101 => 'unknown', 102 => 'unknown']);
    expect(missedStarts())->toBe([]);

    $this->travel(1)->minutes();
    pollFinds(80, [101 => 'running', 102 => 'stopped']);
    expect(array_keys(missedStarts()))->toBe(['db']);
});

it('leaves out one that is off for another reason', function (array $state): void {
    $this->db->forceFill($state)->save();
    restartNode();

    expect(missedStarts())->toBe([])->and(MissedStart::query()->count())->toBe(0);
})->with([
    'suspended' => [['suspended_at' => '2026-01-01 00:00:00']],
    'being installed' => [['lifecycle' => ServerLifecycle::INSTALLING]],
    'flagged' => [['flagged_at' => '2026-01-01 00:00:00', 'flag_reason' => ServerFlagReason::GUEST_MISSING]],
]);

it('takes it off the list once it runs, is suspended or its node is down again', function (Closure $change): void {
    restartNode();
    expect(missedStarts())->toHaveKey('db');

    $change->call($this);

    expect(missedStarts())->toBe([]);
})->with([
    'started since the last poll' => [fn () => app(GuestStateCache::class)->observe($this->db->fresh(), PowerState::RUNNING)],
    'seen running' => [function (): void {
        $this->travel(1)->minutes();
        pollFinds(180, [101 => 'running', 102 => 'running']);
        expect(MissedStart::query()->count())->toBe(0);
    }],
    'suspended' => [fn () => $this->db->forceFill(['suspended_at' => now()])->save()],
    'rebuilt, and left off' => [function (): void {
        $this->db->update(['lifecycle' => ServerLifecycle::INSTALLING]);
        pollFinds(180, [101 => 'running', 102 => 'stopped']);
        $this->db->update(['lifecycle' => ServerLifecycle::READY]);
    }],
    'node down' => [fn () => $this->node->refresh()->forceFill(['status' => NodeStatus::UNREACHABLE])->save()],
    'after a week' => [function (): void {
        $this->travel(8)->days();
        pollFinds(120 + 8 * 86400, [101 => 'running', 102 => 'stopped']);
    }],
]);

it('keeps it on the list over another restart, and asks the node nothing in between', function (): void {
    restartNode();
    Http::assertSentCount(3);

    foreach (range(1, 3) as $minute) {
        $this->travel(1)->minutes();
        pollFinds(120 + $minute * 60, [101 => 'running', 102 => 'stopped']);
    }
    Http::assertSentCount(3);

    $this->tasks['startall'] = null;
    restartNode();

    expect(array_keys(missedStarts()))->toBe(['db'])
        ->and(AuditLog::query()->where('event', AuditEvent::SERVER_START_MISSED)->count())->toBe(1);
});

it('is in the dashboard\'s answer, uncached', function (): void {
    $admin = admin();
    $overview = fn () => $this->actingAs($admin)->getJson('/api/admin/overview')->assertOk()->json('data.missed_starts');

    expect($overview())->toBe([]);

    restartNode();

    expect($overview())->toHaveCount(1)
        ->and($overview()[0])->toMatchArray(['node_id' => $this->node->id, 'node_name' => 'us-west'])
        ->and($overview()[0]['servers'][0])->toMatchArray(['uuid' => $this->db->uuid, 'name' => 'db', 'cause' => 'unknown', 'storage' => null]);
});

it('names servers on the dashboard only for someone who may see servers', function (): void {
    restartNode();
    $this->db->update(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);
    $overview = function (array $abilities) {
        $this->app['auth']->forgetGuards();
        $token = admin()->createToken('monitoring', ApiKeyType::APPLICATION, $abilities)->plainTextToken;

        return $this->withToken($token)->getJson('/api/application/v1/overview')->assertOk()->json('data');
    };

    expect($overview(['overview:read']))
        ->missed_starts->toBe([])
        ->servers->toMatchArray(['failed' => 1, 'only_failed' => null])
        ->and($overview(['overview:read', 'servers:read'])['servers']['only_failed']['name'])->toBe('db');

    $this->db->update(['lifecycle' => ServerLifecycle::READY]);
    expect($overview(['overview:read', 'servers:read'])['missed_starts'])->toHaveCount(1);

    $this->flushHeaders();
    $this->actingAs(operator([AdminPermission::OVERVIEW_READ]))->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.missed_starts', []);
});
