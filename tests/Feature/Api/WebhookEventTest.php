<?php

use App\Data\Server\Migration\AddressChangeData;
use App\Data\Server\Migration\PortChangeData;
use App\Data\Server\OveragePenaltyData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressVersion;
use App\Enums\Network\PortForwardProtocol;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\OveragePenaltyAction;
use App\Enums\Server\SuspensionAction;
use App\Enums\Webhook\WebhookEvent;
use App\Facades\Audit;
use App\Models\Backup;
use App\Models\Server;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Servers\RebuildCancellationService;
use App\Services\Servers\ServerAddressChangeService;
use App\Services\Servers\ServerBandwidthNotifier;
use App\Services\Servers\ServerSuspensionService;
use App\Services\Users\UserSuspensionService;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * The common events (App\Enums\Webhook\WebhookEvent): when each is sent, and what it carries.
 */

beforeEach(function (): void {
    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->update(['external_id' => 'service-7']);
    $this->user->update(['external_id' => 'client-9']);
    $this->server->refresh();
});

function listenTo(WebhookEvent|string ...$events): void
{
    Webhook::create([
        'url' => 'https://hooks.example.test/convoy',
        'events' => array_map(fn ($event) => $event instanceof WebhookEvent ? $event->value : $event, $events),
        'secret' => Webhook::generateSecret(),
    ]);
}

/** @return list<string> */
function sentEvents(): array
{
    return WebhookDelivery::query()->orderBy('id')->pluck('event')->all();
}

function sentData(): array
{
    return WebhookDelivery::query()->sole()->payload['data'];
}

function endDeployment(Server $server, DeploymentType $type, DeploymentStatus $status, array $context = []): void
{
    $deployment = $server->deployments()->create([
        'type' => $type,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
        'context' => $context,
    ]);

    if ($status === DeploymentStatus::FAILED) {
        $deployment->addSteps([['name' => 'some-step', 'status' => DeploymentStatus::PENDING, 'progress_mode' => 'indeterminate']])
            ->sole()
            ->update(['status' => DeploymentStatus::FAILED, 'error_code' => 'timeout', 'error_message' => 'took too long']);
        $deployment->fail();
    } else {
        $deployment->complete();
    }
}

it('names the server and its owner with their external IDs', function (): void {
    listenTo(WebhookEvent::SERVER_READY);

    endDeployment($this->server, DeploymentType::REINSTALL, DeploymentStatus::COMPLETED);

    expect(sentData())
        ->server->toMatchArray(['id' => $this->server->id, 'uuid' => $this->server->uuid, 'external_id' => 'service-7', 'lifecycle' => 'ready'])
        ->user->toBe([
            'id' => $this->user->id,
            'uuid' => $this->user->uuid,
            'external_id' => 'client-9',
            'name' => $this->user->name,
            'email' => $this->user->email,
        ])
        ->deployment->type->toBe('reinstall');
});

it('names the new owner when a server changes hands', function (): void {
    listenTo(WebhookEvent::SERVER_UPDATED);
    $owner = User::factory()->create(['external_id' => 'client-10']);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$this->server->uuid}", ['user_id' => $owner->id])
        ->assertOk();

    expect(sentData())
        ->server->user_id->toBe($owner->id)
        ->user->id->toBe($owner->id)
        ->user->external_id->toBe('client-10');
});

it('says how background work ended', function (DeploymentType $type, DeploymentStatus $status, ?string $event): void {
    listenTo(...WebhookEvent::cases());

    endDeployment($this->server, $type, $status);

    expect(sentEvents())->toBe(array_filter([$event]));

    if ($status === DeploymentStatus::FAILED) {
        expect(sentData()['deployment'])->toMatchArray([
            'failed_step' => 'some-step',
            'error_code' => 'timeout',
            'error_message' => 'took too long',
        ]);
    }
})->with([
    [DeploymentType::INSTALL, DeploymentStatus::COMPLETED, 'server.ready'],
    [DeploymentType::INSTALL, DeploymentStatus::FAILED, 'server.install_failed'],
    [DeploymentType::REINSTALL, DeploymentStatus::FAILED, 'server.install_failed'],
    [DeploymentType::IMPORT, DeploymentStatus::COMPLETED, 'server.ready'],
    [DeploymentType::MIGRATE, DeploymentStatus::COMPLETED, 'server.moved'],
    [DeploymentType::MIGRATE, DeploymentStatus::FAILED, 'server.move_failed'],
    [DeploymentType::RESTORE, DeploymentStatus::COMPLETED, 'backup.restored'],
    [DeploymentType::RESTORE, DeploymentStatus::FAILED, 'backup.restore_failed'],
    // The deleted server says so itself, below.
    [DeploymentType::DELETE, DeploymentStatus::COMPLETED, null],
    [DeploymentType::DELETE, DeploymentStatus::FAILED, 'server.delete_failed'],
]);

it("doesn't call a canceled rebuild a failed one", function (): void {
    listenTo('server.*');

    $deployment = $this->server->deployments()->create([
        'type' => DeploymentType::REINSTALL,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
    $deployment->addSteps([['name' => 'fetch-image', 'status' => DeploymentStatus::RUNNING, 'progress_mode' => 'indeterminate']]);

    app(RebuildCancellationService::class)->cancel($this->server);

    expect(sentEvents())->toBe(['server.reinstall_canceled'])
        ->and(sentData())
        ->server->lifecycle->toBe('ready')
        ->deployment->id->toBe($deployment->id);
});

it('says when a server nears and reaches its bandwidth limit, and what happens then', function (): void {
    listenTo('bandwidth.*');
    $this->server->update(['bandwidth_limit' => 1000, 'overage_penalty' => new OveragePenaltyData(OveragePenaltyAction::THROTTLE, 125_000)]);

    foreach ([850, 900, 1000, 1200] as $usage) {
        $this->server->update(['bandwidth_usage' => $usage]);
        app(ServerBandwidthNotifier::class)->check($this->server);
    }

    [$warning, $exceeded] = WebhookDelivery::query()->orderBy('id')->get()->map->payload->all();

    expect(sentEvents())->toBe(['bandwidth.warning', 'bandwidth.exceeded'])
        ->and($warning['data'])
        ->bandwidth->toMatchArray(['usage' => 850, 'limit' => 1000])
        ->penalty->toEqual(['action' => 'throttle', 'rate' => 125_000])
        ->user->external_id->toBe('client-9')
        ->and($exceeded['data']['bandwidth']['usage'])->toBe(1000);
});

it('says which addresses and ports a move changed', function (): void {
    listenTo(WebhookEvent::SERVER_ADDRESSES_CHANGED);

    app(ServerAddressChangeService::class)->record(
        $this->server,
        [new AddressChangeData(AddressVersion::IPv4, '192.0.2.10', '198.51.100.7')],
        [new PortChangeData(PortForwardProtocol::TCP, 22, '203.0.113.1:10022', null)],
    );

    expect(sentData())
        ->addresses->toEqual([['version' => 'ipv4', 'from' => '192.0.2.10', 'to' => '198.51.100.7']])
        ->ports->{0}->toMatchArray(['protocol' => 'tcp', 'from' => '203.0.113.1:10022', 'to' => null])
        ->user->external_id->toBe('client-9');
});

it('says when a node stops answering and when it answers again', function (): void {
    listenTo('node.*');

    Audit::record(AuditEvent::ADMIN_NODE_UNREACHABLE, $this->node, ['name' => 'a', 'code' => 'timeout', 'message' => 'Took too long']);
    Audit::record(AuditEvent::ADMIN_NODE_RECOVERED, $this->node, ['name' => 'a']);

    [$gone, $back] = WebhookDelivery::query()->orderBy('id')->get()->map->payload->all();
    $node = ['id' => $this->node->id, 'name' => $this->node->name, 'fqdn' => $this->node->fqdn];

    expect(sentEvents())->toBe(['node.unreachable', 'node.recovered'])
        ->and($gone['data'])->toEqual(['node' => $node, 'code' => 'timeout', 'message' => 'Took too long'])
        ->and($back['data'])->toEqual(['node' => $node]);
});

it('says which node a server moved to, and which backup it was restored from', function (): void {
    listenTo(WebhookEvent::SERVER_MOVED, WebhookEvent::BACKUP_RESTORED);

    endDeployment($this->server, DeploymentType::MIGRATE, DeploymentStatus::COMPLETED);
    endDeployment($this->server, DeploymentType::RESTORE, DeploymentStatus::COMPLETED, ['backup' => ['uuid' => 'b-1', 'name' => 'Nightly']]);

    [$moved, $restored] = WebhookDelivery::query()->orderBy('id')->get()->map->payload->all();

    expect($moved['data']['node'])->toBe(['id' => $this->node->id, 'name' => $this->node->name, 'fqdn' => $this->node->fqdn])
        ->and($restored['data']['backup'])->toBe(['uuid' => 'b-1', 'name' => 'Nightly']);
});

it('says when Proxmox moved a server by itself, and a migration only once', function (): void {
    listenTo(WebhookEvent::SERVER_MOVED);

    Audit::record(AuditEvent::ADMIN_SERVER_REHOMED, $this->server, ['from' => 'a', 'to' => 'b', 'disposition' => 'preserve']);
    expect(sentEvents())->toBe([]);

    Audit::record(AuditEvent::ADMIN_SERVER_REHOMED, $this->server, ['from' => 'a', 'to' => 'b']);
    expect(sentEvents())->toBe(['server.moved']);
});

it('says how a backup ended', function (?string $error, string $event): void {
    listenTo('backup.*');
    $backup = Backup::factory()->for($this->server)->create(['completed_at' => null]);

    $backup->update(['completed_at' => now(), 'error_code' => $error]);
    $backup->update(['name' => 'Renamed']);

    expect(sentEvents())->toBe([$event])
        ->and(sentData())
        ->backup->uuid->toBe($backup->uuid)
        ->user->external_id->toBe('client-9');
})->with([
    [null, 'backup.completed'],
    ['timeout', 'backup.failed'],
]);

it('follows a server from its creation to its deletion', function (): void {
    listenTo('server.created', 'server.updated', 'server.deleted');

    $server = Server::factory()->create([
        'node_id' => $this->node->id,
        'user_id' => $this->user->id,
        'storage_id' => $this->server->storage_id,
        'external_id' => 'service-8',
    ]);
    $server->update(['cpu' => $server->cpu + 1, 'name' => 'New name', 'is_started_on_unsuspend' => true]);
    // The panel's own bookkeeping.
    $server->update(['bandwidth_usage' => 5, 'hydrated_at' => now()]);
    $server->delete();

    $deliveries = WebhookDelivery::query()->orderBy('id')->get();

    expect(sentEvents())->toBe(['server.created', 'server.updated', 'server.deleted'])
        ->and($deliveries[1]->payload['data']['changed'])->toBe(['name', 'limits.cpu'])
        ->and($deliveries[2]->payload['data'])
        ->server->external_id->toBe('service-8')
        ->user->external_id->toBe('client-9');
});

it('says when an event happened to the millisecond, with IDs that sort the same way', function (): void {
    listenTo('server.updated');

    foreach (['12:00:00.900', '12:00:01.001', '12:00:01.001', '12:00:01.002'] as $i => $time) {
        Carbon::setTestNow("2026-11-21 {$time}");
        $this->server->update(['name' => "web-{$i}"]);
    }

    $payloads = WebhookDelivery::query()->orderBy('id')->get()->map->payload;

    expect($payloads->pluck('occurred_at')->all())->toBe([
        '2026-11-21T12:00:00.900+00:00', '2026-11-21T12:00:01.001+00:00',
        '2026-11-21T12:00:01.001+00:00', '2026-11-21T12:00:01.002+00:00',
    ])
        ->and($payloads->sortBy('id')->pluck('data.server.name')->all())->toBe(['web-0', 'web-1', 'web-2', 'web-3'])
        ->and(WebhookDelivery::query()->orderBy('id')->pluck('uuid')->all())->toBe($payloads->pluck('id')->all());
});

it('sends nothing for a change that was rolled back', function (): void {
    listenTo('server.updated');

    rescue(fn () => DB::transaction(function (): void {
        $this->server->update(['cpu' => 9]);

        throw new RuntimeException('Proxmox refused it');
    }), report: false);

    expect(sentEvents())->toBe([]);
});

it('says when a server is suspended, also with its owner', function (): void {
    listenTo('server.suspended', 'server.unsuspended');
    // Without a guest there is no node to ask.
    $this->server->update(['lifecycle' => 'deferred_os_selection']);

    app(ServerSuspensionService::class)->toggle($this->server, reason: 'Unpaid invoice');
    // Already suspended.
    app(ServerSuspensionService::class)->toggle($this->server);
    app(ServerSuspensionService::class)->toggle($this->server, SuspensionAction::UNSUSPEND);
    app(UserSuspensionService::class)->suspend($this->user);

    expect(sentEvents())->toBe(['server.suspended', 'server.unsuspended', 'server.suspended'])
        ->and(WebhookDelivery::query()->oldest('id')->first()->payload['data']['reason'])->toBe('Unpaid invoice')
        ->and(WebhookDelivery::query()->latest('id')->first()->payload['data'])
        ->reason->toBeNull()
        ->server->suspended->toBeTrue();
});

it('gives an audit event the IDs of the server or the account it is about', function (): void {
    listenTo('admin.server.updated', 'admin.user.updated', 'admin.node.updated');

    Audit::record(AuditEvent::ADMIN_SERVER_UPDATED, $this->server);
    Audit::record(AuditEvent::ADMIN_USER_UPDATED, $this->user);
    Audit::record(AuditEvent::ADMIN_NODE_UPDATED, $this->node);

    [$server, $user, $node] = WebhookDelivery::query()->orderBy('id')->get()->map(fn ($delivery) => $delivery->payload['data'])->all();

    expect($server)->event->toBe('admin.server.updated')
        ->server->external_id->toBe('service-7')
        ->user->external_id->toBe('client-9')
        ->and($user)->not->toHaveKey('server')->user->external_id->toBe('client-9')
        ->and($node)->not->toHaveKeys(['server', 'user']);
});

it('keeps sending the names from before', function (): void {
    listenTo(...WebhookEvents::former());

    endDeployment($this->server, DeploymentType::INSTALL, DeploymentStatus::COMPLETED);
    endDeployment($this->server, DeploymentType::INSTALL, DeploymentStatus::FAILED);
    endDeployment($this->server, DeploymentType::MIGRATE, DeploymentStatus::COMPLETED);
    endDeployment($this->server, DeploymentType::MIGRATE, DeploymentStatus::FAILED);
    Backup::factory()->for($this->server)->create(['completed_at' => null])->update(['completed_at' => now()]);
    Backup::factory()->for($this->server)->create(['completed_at' => null])->update(['completed_at' => now(), 'error_code' => 'timeout']);

    expect(sentEvents())->toBe(WebhookEvents::former());
});

it('lists the common events first, and each name once', function (): void {
    $listed = $this->actingAs(admin())
        ->getJson('/api/admin/webhooks/events')
        ->assertOk()
        ->json('data');

    expect(array_slice($listed, 0, count(WebhookEvent::cases())))->toBe(array_column(WebhookEvent::cases(), 'value'))
        ->and($listed)->toContain(...WebhookEvents::former())
        ->and(array_unique($listed))->toHaveCount(count($listed));
});

it('explains every common event in the API docs', function (): void {
    $docs = file_get_contents(base_path('docs/api.md'));

    foreach (WebhookEvent::cases() as $event) {
        expect($docs)->toContain("| `{$event->value}` |");
    }
});
