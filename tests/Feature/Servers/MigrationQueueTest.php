<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\StartQueuedMigrationsJob;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\QueuedMigration;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Nodes\NodeChangePause;
use App\Services\Servers\MigrationQueueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->cluster = Cluster::factory()->create();
    [$this->source, $this->target] = collect(['pve1', 'pve2'])->map(fn (string $name) => Node::factory()
        ->create(['name' => $name, 'display_name' => $name, 'cluster_id' => $this->cluster->id]))->all();
    $this->storage = Storage::factory()->create(['cluster_id' => $this->cluster->id]);
    $this->source->storages()->attach($this->storage);
    $this->target->storages()->attach($this->storage);

    $this->servers = collect(['web', 'mail', 'db'])->map(fn (string $name) => Server::factory()->create([
        'name' => $name,
        'node_id' => $this->source->id,
        'network_interface_id' => null,
        'storage_id' => $this->storage->id,
        'user_id' => User::factory(),
    ]));

    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->actingAs($this->admin);
    fakeMigrationPreflight();

    $this->add = fn (array $input = []) => $this->postJson('/api/admin/servers/migrations', [
        'node_id' => $this->target->id,
        'servers' => $this->servers->pluck('uuid')->all(),
        ...$input,
    ]);
    $this->advance = fn () => app(MigrationQueueService::class)->advance();
    $this->moving = fn () => Server::query()->where('lifecycle', ServerLifecycle::MIGRATING)->pluck('name')->all();
    /** The move that runs now is over. */
    $this->finish = function (bool $works = true): void {
        $deployment = QueuedMigration::query()->whereNotNull('deployment_id')->sole()->deployment;
        $works ? $deployment->server->update(['node_id' => $this->target->id]) : null;
        $works ? $deployment->complete() : $deployment->fail();
    };
});

it('moves servers one after another, in the order given', function (): void {
    ($this->add)()->assertNoContent();
    Queue::assertPushed(StartQueuedMigrationsJob::class);

    ($this->advance)();
    ($this->advance)();
    expect(($this->moving)())->toBe(['web']);

    ($this->finish)();
    ($this->advance)();
    expect(($this->moving)())->toBe(['mail']);

    // One that fails doesn't hold up the ones behind it.
    ($this->finish)(works: false);
    ($this->advance)();
    expect(($this->moving)())->toBe(['db']);

    ($this->finish)();
    ($this->advance)();
    expect(QueuedMigration::count())->toBe(0);
});

it('starts the next one as soon as a move is over', function (): void {
    ($this->add)();
    ($this->advance)();
    Queue::fake();

    ($this->finish)();

    Queue::assertPushed(StartQueuedMigrationsJob::class);
});

it('says in the servers list what waits to move, and records who asked for it', function (): void {
    ($this->add)();
    ($this->advance)();

    $servers = collect($this->getJson('/api/admin/servers?filter[status]=migrating')->assertOk()->json('data'))->keyBy('name');
    expect($servers)->toHaveCount(3)
        ->and($servers['web'])->lifecycle->toBe('migrating')->waits_to_move_to->toBeNull()
        ->and($servers['mail'])->lifecycle->toBe('ready')->waits_to_move_to->toBe('pve2');

    $this->getJson("/api/admin/servers/{$this->servers[1]->uuid}")->assertJsonPath('data.waits_to_move_to', 'pve2');

    expect(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_MIGRATION_QUEUED)->count())->toBe(3)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_MIGRATED)->sole()->actor_id)->toBe($this->admin->id);
});

it('records why a server could not move at its turn and goes on', function (Closure $change, string $reason): void {
    ($this->add)();
    $change($this->servers[0], $this->source);

    ($this->advance)();

    $web = $this->servers[0]->fresh();
    expect($web->lifecycle)->toBe(ServerLifecycle::MIGRATION_FAILED)
        ->and($web->deployments()->sole())
        ->status->toBe(DeploymentStatus::FAILED)
        ->steps->first()->error_code->toBe('refused')
        ->steps->first()->error_message->toContain($reason)
        ->and(($this->moving)())->toBe(['mail'])
        ->and(QueuedMigration::query()->where('server_id', $web->id)->exists())->toBeFalse();
})->with([
    'no network for it there' => [
        fn (Server $server, Node $source) => $server->update(['network_interface_id' => $source->networkInterfaces()->create(['name' => 'vmbr9'])->id]),
        'Convoy knows of no network on pve2',
    ],
    'flagged meanwhile' => [
        fn (Server $server) => $server->forceFill(['flag_reason' => ServerFlagReason::IDENTITY_MISMATCH, 'flagged_at' => now()])->save(),
        'is flagged',
    ],
]);

it('lets a busy server wait and takes the next one', function (): void {
    ($this->add)();
    $this->servers[0]->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);

    ($this->advance)();
    expect(($this->moving)())->toBe(['mail']);

    $this->servers[0]->update(['lifecycle' => ServerLifecycle::READY]);
    ($this->finish)();
    ($this->advance)();
    expect(($this->moving)())->toBe(['web']);
});

it('lets a server wait that got busy while the nodes were asked', function (): void {
    ($this->add)();
    $web = $this->servers[0];
    Server::retrieved(function (Server $server) use ($web): void {
        // Between the look at the queue and the start of the move.
        if ($server->is($web) && DB::transactionLevel() > 1) {
            $server->lifecycle = ServerLifecycle::RESTORING_BACKUP;
        }
    });

    ($this->advance)();

    expect($web->deployments()->count())->toBe(0)
        ->and(QueuedMigration::query()->waiting()->where('server_id', $web->id)->exists())->toBeTrue()
        ->and(($this->moving)())->toBe(['mail']);
});

it('waits for a node that is cut off from its cluster', function (): void {
    ($this->add)();
    $this->target->forceFill(['has_quorum' => false])->save();

    ($this->advance)();

    expect(($this->moving)())->toBe([])->and(QueuedMigration::count())->toBe(3);
});

it('takes servers out of the queue, but not the one that is moving', function (): void {
    ($this->add)();
    ($this->advance)();

    $this->deleteJson('/api/admin/servers/migrations', ['servers' => $this->servers->pluck('uuid')->all()])->assertNoContent();

    expect(QueuedMigration::query()->sole()->server_id)->toBe($this->servers[0]->id)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_MIGRATION_CANCELED)->count())->toBe(2);
});

it('leaves out servers that are on the node already, and one that moves by hand', function (): void {
    $this->servers[2]->update(['node_id' => $this->target->id]);
    ($this->add)();
    expect(QueuedMigration::count())->toBe(2);

    $this->postJson("/api/admin/servers/{$this->servers[1]->uuid}/migration", ['node_id' => $this->target->id])->assertSuccessful();

    expect(QueuedMigration::query()->sole()->server_id)->toBe($this->servers[0]->id);
});

it('refuses the node the servers are on', function (): void {
    ($this->add)(['node_id' => $this->source->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['node_id' => 'The servers are already on pve1.']);

    $this->postJson("/api/admin/servers/{$this->servers[0]->uuid}/migration", ['node_id' => $this->source->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['node_id' => 'The server is already on this node.']);

    expect(QueuedMigration::count())->toBe(0)
        ->and($this->servers[0]->deployments()->count())->toBe(0);
});

it('refuses a node that takes no servers, and a storage it does not have', function (): void {
    $other = Storage::factory()->create();
    ($this->add)(['storage_id' => $other->id])->assertJsonValidationErrorFor('storage_id');

    $this->target->update(['is_accepting_servers' => false]);
    ($this->add)()->assertConflict()->assertJsonPath('code', 'node_not_accepting_servers');

    expect(QueuedMigration::count())->toBe(0);
});

it('moves nothing while changes to nodes are paused', function (): void {
    ($this->add)();
    app(NodeChangePause::class)->begin();

    foreach ((new StartQueuedMigrationsJob)->middleware() as $middleware) {
        $middleware->handle(new StartQueuedMigrationsJob, fn () => $this->fail('It ran.'));
        break;
    }

    $this->deleteJson('/api/admin/servers/migrations', ['servers' => [$this->servers[0]->uuid]])->assertNoContent();
    ($this->add)()->assertConflict();

    expect(QueuedMigration::count())->toBe(2);
});
