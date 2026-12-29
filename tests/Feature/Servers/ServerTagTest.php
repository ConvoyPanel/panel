<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Jobs\Server\SyncServerProxmoxTagsJob;
use App\Jobs\Webhooks\SendBatchWebhooksJob;
use App\Models\AuditLog;
use App\Models\FirewallPolicy;
use App\Models\Server;
use App\Models\Webhook;
use App\Services\Servers\ServerTagService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Tags on a server: setting them, who sees them, and their copy in Proxmox.
 */
beforeEach(function (): void {
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->endpoint = "/api/admin/servers/{$this->server->uuid}";
});

/** Another server on the same node. */
function sibling(array $attributes = []): Server
{
    return Server::factory()->for(test()->node)->create(['storage_id' => test()->server->storage_id, ...$attributes]);
}

/** Fakes a guest whose config has these tags, and answers its next write with a status. */
function fakeGuestTags(?string $tags, int $status = 200): void
{
    $config = serverConfigFixture($tags === null ? [] : ['tags' => $tags]);

    if ($tags === null) {
        unset($config['data']['tags']);
    }

    Http::fake(fn (Request $request) => $request->method() === 'PUT'
        ? Http::response(['data' => null], $status)
        : Http::response($config));
}

/** @return list<array<string, mixed>> the config writes sent to Proxmox */
function tagWrites(): array
{
    return collect(Http::recorded())
        ->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $request) => $request->method() === 'PUT')
        ->map(fn (Request $request) => collect($request->data())->only(['tags', 'delete'])->all())
        ->values()
        ->all();
}

describe('one server', function (): void {
    it('saves the tags, normalized, and queues their copy', function (): void {
        $this->actingAs(admin())
            ->patchJson($this->endpoint, ['tags' => ['noMail ', 'managed', 'nomail']])
            ->assertOk()
            ->assertJsonPath('data.tags', ['managed', 'nomail']);

        expect($this->server->fresh()->tags)->toBe(['managed', 'nomail']);
        Queue::assertPushed(SyncServerProxmoxTagsJob::class, 1);
        // No policy covers tagged servers, so the firewall has nothing to change.
        Queue::assertNotPushed(SyncServerFirewallPoliciesJob::class);
    });

    it("syncs the server's firewall policies when one covers tagged servers", function (): void {
        FirewallPolicy::factory()->forServerTags(['nomail'])->create();

        $this->actingAs(admin())->patchJson($this->endpoint, ['tags' => ['nomail']])->assertOk();

        Queue::assertPushed(SyncServerFirewallPoliciesJob::class, 1);
    });

    it('does nothing when the tags stay as they were', function (): void {
        $this->server->update(['tags' => ['nomail']]);

        $this->actingAs(admin())->patchJson($this->endpoint, ['tags' => ['nomail']])->assertOk();

        Queue::assertNotPushed(SyncServerProxmoxTagsJob::class);
        expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_TAGS_UPDATED)->exists())->toBeFalse();
    });

    it('keeps the tags when the request leaves them out', function (): void {
        $this->server->update(['tags' => ['nomail']]);

        $this->actingAs(admin())->patchJson($this->endpoint, ['name' => 'renamed'])->assertOk();

        expect($this->server->fresh()->tags)->toBe(['nomail']);
    });

    it('refuses a tag with a space', function (): void {
        $this->actingAs(admin())
            ->patchJson($this->endpoint, ['tags' => ['no mail']])
            ->assertJsonValidationErrors('tags.0');
    });

    it('records the change where only admins see it', function (): void {
        $this->server->update(['tags' => ['nomail', 'managed']]);

        $this->actingAs(admin())->patchJson($this->endpoint, ['tags' => ['managed', 'vip']])->assertOk();

        expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_TAGS_UPDATED)->sole()->properties->all())
            ->toBe(['added' => ['vip'], 'removed' => ['nomail']])
            ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_UPDATED)->exists())->toBeFalse();

        $this->actingAs($this->owner)
            ->getJson("/api/client/v1/servers/{$this->server->uuid}/audit-logs")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });

    it("never shows a server's tags to its owner", function (): void {
        $this->server->update(['tags' => ['nomail']]);

        $this->actingAs($this->owner)
            ->getJson("/api/client/v1/servers/{$this->server->uuid}")
            ->assertOk()
            ->assertJsonPath('data.tags', null)
            ->assertDontSee('nomail');

        $this->actingAs($this->owner)->getJson('/api/client/v1/servers')->assertOk()->assertDontSee('nomail');
    });
});

describe('several servers', function (): void {
    it('adds and takes off tags, leaving the others', function (): void {
        $this->server->update(['tags' => ['managed', 'old']]);
        $other = sibling(['tags' => ['nomail', 'vip']]);
        $untouched = sibling(['tags' => ['old']]);

        $this->actingAs(admin())
            ->patchJson('/api/admin/servers/tags', [
                'servers' => [$this->server->uuid, $other->uuid],
                'add' => ['NoMail'],
                'remove' => ['old'],
            ])
            ->assertNoContent();

        expect($this->server->fresh()->tags)->toBe(['managed', 'nomail'])
            ->and($other->fresh()->tags)->toBe(['nomail', 'vip'])
            ->and($untouched->fresh()->tags)->toBe(['old'])
            // The second server already had it.
            ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_TAGS_UPDATED)->count())->toBe(1);
        Queue::assertPushed(SyncServerProxmoxTagsJob::class, 1);
    });

    it('counts a change another admin made since the servers were read', function (): void {
        // As if their request had been waiting for the lock of ours.
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'for update')) {
                expect($query->sql)->toContain('"servers"');
                $this->locked = true;
            }
        });

        $this->actingAs(admin())
            ->patchJson('/api/admin/servers/tags', ['servers' => [$this->server->uuid], 'add' => ['nomail']])
            ->assertNoContent();
        $this->patchJson('/api/admin/servers/tags', ['servers' => [$this->server->uuid], 'add' => ['vip']])
            ->assertNoContent();

        expect($this->locked ?? false)->toBeTrue()
            ->and($this->server->fresh()->tags)->toBe(['nomail', 'vip']);
    });

    it('is one line in the audit log, with the servers behind it, and one webhook event each', function (): void {
        $webhook = Webhook::create([
            'url' => 'https://hooks.example.com/convoy',
            'secret' => 'whsec_test',
            'events' => [AuditEvent::ADMIN_SERVER_TAGS_UPDATED->value],
            'is_enabled' => true,
        ]);
        $servers = [$this->server, sibling(), sibling(['tags' => ['old']])];
        $admin = admin();

        $this->actingAs($admin)
            ->patchJson('/api/admin/servers/tags', [
                'servers' => array_map(fn (Server $server) => $server->uuid, $servers),
                'add' => ['nomail'],
                'remove' => ['old'],
            ])
            ->assertNoContent();

        $line = $this->getJson('/api/admin/audit-logs?collapse_batches=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.batch_size', 3)
            ->assertJsonPath('data.0.actor.id', $admin->id)
            // Of the server that changed most.
            ->assertJsonPath('data.0.properties', ['added' => ['nomail'], 'removed' => ['old']])
            ->json('data.0');

        $this->getJson("/api/admin/audit-logs?filter[batch]={$line['batch']}")
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.batch_size', null);
        // Asked about one server, its own entry shows.
        $this->getJson("/api/admin/audit-logs?collapse_batches=1&filter[subject_id]={$servers[1]->id}")
            ->assertJsonCount(1, 'data');

        expect($webhook->deliveries()->count())->toBe(0);
        Queue::assertPushed(SendBatchWebhooksJob::class, function (SendBatchWebhooksJob $job) {
            app()->call([$job, 'handle']);

            return true;
        });
        expect($webhook->deliveries()->count())->toBe(3)
            ->and($webhook->deliveries()->first()->payload['data']['subject']['type'])->toBe('server');
    });

    it('tells webhooks which servers were updated, and when', function (): void {
        $webhook = Webhook::create(['url' => 'https://hooks.example.com', 'secret' => 'whsec_test', 'events' => ['server.updated']]);
        $untouched = sibling(['tags' => ['nomail']]);
        CarbonImmutable::setTestNow('2026-12-24 15:52:37.250');

        $this->actingAs(admin())
            ->patchJson('/api/admin/servers/tags', ['servers' => [$this->server->uuid, $untouched->uuid], 'add' => ['nomail']])
            ->assertNoContent();
        // The queue took a moment to get to it.
        CarbonImmutable::setTestNow('2026-12-24 15:52:40');
        Queue::assertPushed(SendBatchWebhooksJob::class, fn (SendBatchWebhooksJob $job) => app()->call([$job, 'handle']) === null);

        expect($webhook->deliveries()->sole()->payload)
            ->occurred_at->toBe('2026-12-24T15:52:37.250+00:00')
            ->data->server->id->toBe($this->server->id)
            ->data->changed->toBe(['tags']);
    });

    it('changes nothing when one of the servers is gone', function (): void {
        $this->actingAs(admin())
            ->patchJson('/api/admin/servers/tags', [
                'servers' => [$this->server->uuid, fake()->uuid()],
                'add' => ['nomail'],
            ])
            ->assertJsonValidationErrors('servers');

        expect($this->server->fresh()->tags)->toBe([]);
    });

    it('refuses more tags than a server can have', function (): void {
        $this->server->update(['tags' => array_map(fn (int $i) => "tag-{$i}", range(1, 32))]);

        $this->actingAs(admin())
            ->patchJson('/api/admin/servers/tags', ['servers' => [$this->server->uuid], 'add' => ['nomail']])
            ->assertJsonValidationErrors('add');
    });

    it('is closed to clients', function (): void {
        $this->actingAs($this->owner)
            ->patchJson('/api/admin/servers/tags', ['servers' => [$this->server->uuid], 'add' => ['nomail']])
            ->assertForbidden();
    });
});

it('lists the tags in use and filters servers by them', function (): void {
    $this->server->update(['tags' => ['managed', 'nomail']]);
    sibling(['tags' => ['nomail']]);
    sibling();

    $this->actingAs(admin())
        ->getJson('/api/admin/servers/tags')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['tag' => 'managed', 'server_count' => 1],
            ['tag' => 'nomail', 'server_count' => 2],
        ]]);

    $this->getJson('/api/admin/servers?filter[tags]=nomail')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/admin/servers?filter[tags]=nomail,managed')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.uuid', $this->server->uuid);
});

describe('the copy in Proxmox', function (): void {
    it('is made again when the node is back or the guest was locked too long', function (): void {
        $this->server->update(['lifecycle' => ServerLifecycle::READY]);
        app(ServerTagService::class)->set($this->server, ['nomail']);
        expect($this->server->fresh()->proxmox_tags_pending)->toBeTrue();

        // Away: nothing is tried, and the copy stays noted.
        $this->node->forceFill(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()])->save();
        fakeGuestTags(null);
        app()->call([new SyncServerProxmoxTagsJob($this->server->id), 'handle']);
        Http::assertNothingSent();

        $this->node->forceFill(['status' => NodeStatus::ONLINE])->save();
        Queue::fake();
        $this->artisan('nodes:catch-up')->assertSuccessful();
        Queue::assertPushed(SyncServerProxmoxTagsJob::class, 1);

        app()->call([new SyncServerProxmoxTagsJob($this->server->id), 'handle']);
        expect($this->server->fresh()->proxmox_tags_pending)->toBeFalse();

        Queue::fake();
        $this->artisan('nodes:catch-up')->assertSuccessful();
        Queue::assertNotPushed(SyncServerProxmoxTagsJob::class);
    });

    it('takes off the tags a restored backup brought back', function (): void {
        $tags = app(ServerTagService::class);
        $this->server->refresh();
        $tags->set($this->server, ['late', 'nomail']);
        $tags->set($this->server, ['nomail']);
        // The guest as it was at the time of the backup.
        fakeGuestTags('byhand;late;nomail');

        $tags->reclaimTags($this->server->refresh());
        $tags->syncToProxmox($this->server);

        expect(tagWrites())->toBe([['tags' => 'byhand;nomail']])
            ->and($this->server->fresh()->proxmox_tags)->toBe(['nomail']);
    });

    it('waits for a server that has no guest yet', function (): void {
        $this->server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

        app(ServerTagService::class)->set($this->server, ['nomail']);

        Queue::assertNotPushed(SyncServerProxmoxTagsJob::class);
    });

    it('adds the tags beside the ones already there', function (): void {
        $this->server->update(['tags' => ['nomail']]);
        fakeGuestTags('byhand');

        app(ServerTagService::class)->syncToProxmox($this->server);

        expect(tagWrites())->toBe([['tags' => 'byhand;nomail']])
            ->and($this->server->fresh()->proxmox_tags)->toBe(['nomail']);
    });

    it('takes off only the tags Convoy put there', function (): void {
        $this->server->forceFill(['tags' => [], 'proxmox_tags' => ['nomail']])->save();
        fakeGuestTags('byhand;nomail');

        app(ServerTagService::class)->syncToProxmox($this->server);

        expect(tagWrites())->toBe([['tags' => 'byhand']])
            ->and($this->server->fresh()->proxmox_tags)->toBe([]);
    });

    it('clears the setting when no tag is left', function (): void {
        $this->server->forceFill(['tags' => [], 'proxmox_tags' => ['nomail']])->save();
        fakeGuestTags('nomail');

        app(ServerTagService::class)->syncToProxmox($this->server);

        expect(tagWrites())->toBe([['delete' => 'tags']]);
    });

    it('leaves a tag somebody else added, even after Convoy drops the same one', function (): void {
        $this->server->update(['tags' => ['nomail']]);
        fakeGuestTags('nomail');
        $tags = app(ServerTagService::class);

        $tags->syncToProxmox($this->server);
        $this->server->update(['tags' => []]);
        $tags->syncToProxmox($this->server->fresh());

        expect(tagWrites())->toBe([]);
    });

    it('goes on when Proxmox refuses the tags', function (): void {
        $this->server->update(['tags' => ['nomail']]);
        fakeGuestTags(null, 403);

        app(ServerTagService::class)->syncToProxmox($this->server);

        expect($this->server->fresh())
            ->tags->toBe(['nomail'])
            ->proxmox_tags->toBe([]);
    });

    it('asks Proxmox nothing about a server with no tags', function (): void {
        fakeGuestTags(null);

        app(ServerTagService::class)->syncToProxmox($this->server);

        Http::assertNothingSent();
    });

    it('leaves a server that is being deleted alone', function (): void {
        $this->server->update(['lifecycle' => ServerLifecycle::DELETING]);

        app(ServerTagService::class)->set($this->server, ['nomail']);

        Queue::assertNotPushed(SyncServerProxmoxTagsJob::class);
    });
});
