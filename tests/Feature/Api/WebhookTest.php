<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Webhook\WebhookDeliveryStatus;
use App\Facades\Audit;
use App\Jobs\Webhooks\DeliverWebhookJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Relay;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Api\CreateApplicationTokenService;
use App\Services\Webhooks\WebhookSigner;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function webhook(array $events = ['*'], array $attributes = []): Webhook
{
    return Webhook::create([
        'url' => 'https://hooks.example.test/convoy',
        'events' => $events,
        'secret' => Webhook::generateSecret(),
        ...$attributes,
    ]);
}

/** The suite fakes the queue, so a delivery is run by hand where a test needs it sent. */
function deliverNow(WebhookDelivery $delivery): void
{
    app()->call([new DeliverWebhookJob($delivery), 'handle']);
}

function delivery(Webhook $webhook): WebhookDelivery
{
    return $webhook->deliveries()->create([
        'event' => WebhookEvents::PING,
        'payload' => ['id' => 'x'],
        'status' => WebhookDeliveryStatus::PENDING,
    ]);
}

/** Runs a queued job, and returns the one it queued in turn, if any. */
function runQueued(DeliverWebhookJob $job): ?DeliverWebhookJob
{
    $before = Queue::pushed(DeliverWebhookJob::class)->count();
    // As the worker does, with the models read again.
    app()->call([unserialize(serialize($job)), 'handle']);

    return Queue::pushed(DeliverWebhookJob::class)->skip($before)->first();
}

function deliver(WebhookDelivery $delivery, int $attempt = 1): ?DeliverWebhookJob
{
    $job = new DeliverWebhookJob($delivery);
    $job->attempt = $attempt;

    return runQueued($job);
}

describe('subscriptions', function (): void {
    it('queues a delivery for an audit event a webhook subscribes to', function (): void {
        $hook = webhook(['admin.relay.*']);

        $relay = Relay::factory()->create();

        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: $relay);

        $delivery = WebhookDelivery::query()->sole();
        expect($delivery->webhook_id)->toBe($hook->id)
            ->and($delivery->event)->toBe('admin.relay.created')
            ->and($delivery->payload['id'])->toBe($delivery->uuid)
            ->and($delivery->payload['data']['subject']['id'])->toBe($relay->id);

        Queue::assertPushed(DeliverWebhookJob::class);
    });

    it('ignores events nobody subscribed to, and disabled webhooks', function (): void {
        webhook(['server.backup.completed']);
        webhook(['*'], ['is_enabled' => false]);

        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());

        expect(WebhookDelivery::query()->count())->toBe(0);
        Queue::assertNotPushed(DeliverWebhookJob::class);
    });

    it('sends nothing when the action rolls back', function (): void {
        webhook();

        try {
            DB::transaction(function (): void {
                Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        // The delivery row rolled back with the action, so the queued job has nothing to send.
        expect(WebhookDelivery::query()->count())->toBe(0);
    });

    it('reports a finished install', function (): void {
        webhook([WebhookEvents::SERVER_INSTALLATION_COMPLETED]);
        [, , $server] = createServerModel();
        $server->update(['external_id' => 'whmcs-9']);
        $deployment = $server->deployments()->create([
            'type' => DeploymentType::INSTALL,
            'status' => DeploymentStatus::RUNNING,
            'should_start_on_completion' => false,
            'requested_at' => now(),
        ]);

        $deployment->update(['status' => DeploymentStatus::COMPLETED]);

        $delivery = WebhookDelivery::query()->sole();
        expect($delivery->event)->toBe('server.installation.completed')
            ->and($delivery->payload['data']['server']['external_id'])->toBe('whmcs-9')
            ->and($delivery->payload['data']['deployment']['type'])->toBe('install');
    });

    it('reports a failed backup once', function (): void {
        webhook(['server.backup.*']);
        [, , $server] = createServerModel();
        $backup = Backup::factory()->for($server)->create(['completed_at' => null]);

        $backup->update(['completed_at' => now(), 'error_code' => 'timeout', 'error_message' => 'took too long']);
        $backup->update(['name' => 'renamed']);

        $delivery = WebhookDelivery::query()->sole();
        expect($delivery->event)->toBe('server.backup.failed')
            ->and($delivery->payload['data']['backup']['error_code'])->toBe('timeout');
    });
});

describe('delivery', function (): void {
    it('signs the body with the webhook secret', function (): void {
        Http::fake(['hooks.example.test/*' => Http::response('ok')]);
        $hook = webhook();

        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());
        deliverNow(WebhookDelivery::query()->sole());

        $delivery = WebhookDelivery::query()->sole()->fresh();
        expect($delivery->status)->toBe(WebhookDeliveryStatus::SUCCEEDED)
            ->and($delivery->attempts)->toBe(1)
            ->and($delivery->response_status)->toBe(200);

        Http::assertSent(function (ClientRequest $request) use ($hook, $delivery) {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('Convoy-Signature')[0], $parts);
            $expected = app(WebhookSigner::class)->sign($hook->secret, (int) $parts[1], $request->body());

            return $request->header('Convoy-Event')[0] === 'admin.relay.created'
                && $request->header('Convoy-Delivery')[0] === $delivery->uuid
                && hash_equals($expected, $parts[2])
                && $request['id'] === $delivery->uuid;
        });
    });

    it('records a receiver that refused and leaves it to retry', function (): void {
        Http::fake(['hooks.example.test/*' => Http::response('nope', 500)]);
        webhook();

        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());
        deliverNow(WebhookDelivery::query()->sole());

        $delivery = WebhookDelivery::query()->sole()->fresh();
        expect($delivery->status)->toBe(WebhookDeliveryStatus::PENDING)
            ->and($delivery->response_status)->toBe(500)
            ->and($delivery->error)->toBe('The receiver answered 500.');
    });

    it('connects to the address it checked', function (array $addresses, string $expected): void {
        fakeDns(['hooks.example.test' => $addresses]);
        $options = null;
        Http::fake(function (ClientRequest $request, array $sent) use (&$options) {
            $options = $sent;

            return Http::response('ok');
        });
        webhook();

        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());
        deliverNow(WebhookDelivery::query()->sole());

        expect($options['curl'][CURLOPT_CONNECT_TO])->toBe([$expected])
            ->and($options['allow_redirects'])->toBeFalse();
    })->with([
        'IPv4' => [['93.184.216.34'], '::93.184.216.34:'],
        'IPv6' => [['2606:2800:220:1::1'], '::[2606:2800:220:1::1]:'],
        'the public one of two' => [['10.0.0.1', '93.184.216.34'], '::93.184.216.34:'],
    ]);

    it('sends nothing to a name that leads to a private address by then', function (): void {
        Http::fake();
        fakeDns(['hooks.example.test' => ['169.254.169.254']]);
        webhook();

        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());
        deliverNow(WebhookDelivery::query()->sole());

        Http::assertNothingSent();
        expect(WebhookDelivery::query()->sole())
            ->status->toBe(WebhookDeliveryStatus::PENDING)
            ->error->toContain("hooks.example.test isn't a public address.");
    });

    it('does not follow a redirect', function (): void {
        Http::fake(['hooks.example.test/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/'])]);
        webhook();

        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());
        deliverNow(WebhookDelivery::query()->sole());

        Http::assertSentCount(1);
        expect(WebhookDelivery::query()->sole()->error)->toContain('a redirect');
    });

    it('has its own queue', function (): void {
        webhook();
        Audit::record(AuditEvent::ADMIN_RELAY_CREATED, subject: Relay::factory()->create());

        Queue::assertPushedOn('webhooks', DeliverWebhookJob::class);
        expect(config('horizon.defaults.supervisor-webhooks.queue'))->toBe(['webhooks'])
            ->and(config('horizon.environments.production'))->toHaveKey('supervisor-webhooks');
    });

    it('tries six times, later each time, and says when the next one is', function (): void {
        $this->freezeSecond();
        Http::fake(['hooks.example.test/*' => Http::response('nope', 500)]);
        $delivery = delivery(webhook());

        foreach ([10, 60, 300, 1800, 7200] as $try => $wait) {
            expect(deliver($delivery, $try + 1)?->delay)->toBe($wait)
                ->and($delivery->refresh())
                ->status->toBe(WebhookDeliveryStatus::PENDING)
                ->attempts->toBe($try + 1)
                ->and((int) now()->diffInSeconds($delivery->next_attempt_at))->toBe($wait);
        }

        expect(deliver($delivery, 6))->toBeNull()
            ->and($delivery->refresh())
            ->status->toBe(WebhookDeliveryStatus::FAILED)
            ->next_attempt_at->toBeNull();
    });

    it('waits as long as the receiver asks', function (Closure $retryAfter, int $wait): void {
        $this->freezeSecond();
        Http::fake(['hooks.example.test/*' => Http::response('', 429, ['Retry-After' => $retryAfter()])]);

        expect(deliver(delivery(webhook()))?->delay)->toBe($wait);
    })->with([
        'seconds' => [fn () => '90', 90],
        'a date' => [fn () => now()->addMinutes(5)->toRfc7231String(), 300],
        'less than the schedule' => [fn () => '1', 10],
        'at most a day' => [fn () => '999999', 86400],
        'nonsense' => [fn () => 'soon', 10],
    ]);

    it('stops when the webhook is turned off, unless it was sent by hand', function (): void {
        Http::fake(['hooks.example.test/*' => Http::response('ok')]);
        $hook = webhook(['*'], ['is_enabled' => false]);
        $delivery = delivery($hook);

        deliver($delivery);

        Http::assertNothingSent();
        expect($delivery->refresh())
            ->status->toBe(WebhookDeliveryStatus::FAILED)
            ->error->toBe('The webhook was disabled.');

        $this->actingAs(admin())
            ->postJson("/api/admin/webhooks/{$hook->uuid}/deliveries/{$delivery->uuid}/redeliver")
            ->assertCreated();
        runQueued(Queue::pushed(DeliverWebhookJob::class)->last());

        expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::SUCCEEDED);
    });

    it('drops the retries left when a delivery is sent again', function (): void {
        Http::fake(['hooks.example.test/*' => Http::response('nope', 500)]);
        $hook = webhook();
        $retry = deliver($delivery = delivery($hook));

        $this->actingAs(admin())
            ->postJson("/api/admin/webhooks/{$hook->uuid}/deliveries/{$delivery->uuid}/redeliver")
            ->assertCreated()
            ->assertJsonPath('data.next_attempt_at', null);

        runQueued($retry);
        Http::assertSentCount(1);

        // The six tries start over.
        expect(runQueued(Queue::pushed(DeliverWebhookJob::class)->last())?->attempt)->toBe(2);
    });

    it('sends at most two deliveries of one webhook at a time', function (): void {
        Http::fake(['hooks.example.test/*' => Http::response('ok')]);
        $busy = webhook();
        $other = webhook();
        $locks = [Cache::lock("webhooks:{$busy->id}:sending:1", 30), Cache::lock("webhooks:{$busy->id}:sending:2", 30)];
        foreach ($locks as $lock) {
            $lock->get();
        }

        $waiting = deliver(delivery($busy));
        deliver(delivery($other));

        Http::assertSentCount(1);
        // Waiting for its turn isn't an attempt.
        expect($waiting)->attempt->toBe(1)->delay->toBe(3);

        $locks[0]->release();
        expect(runQueued($waiting))->toBeNull();
        Http::assertSentCount(2);
    });

    it('counts a webhook as failing after three failed attempts in a row', function (): void {
        $answer = 500;
        Http::fake(['hooks.example.test/*' => function () use (&$answer) {
            return Http::response('', $answer);
        }]);
        $hook = webhook();
        $url = "/api/admin/webhooks/{$hook->uuid}";
        $this->actingAs(admin());

        deliver(delivery($hook));
        deliver(delivery($hook));
        $this->getJson($url)->assertJsonPath('data.failing_since', null);

        deliver(delivery($hook));
        expect($this->getJson($url)->json('data.failing_since'))->not->toBeNull()
            ->and($this->getJson('/api/admin/overview')->json('data.failing_webhooks'))->toBe(1);

        $answer = 200;
        deliver(delivery($hook));
        $this->getJson($url)->assertJsonPath('data.failing_since', null);
    });

    it('signs with the old secret as well for a day after a rotation', function (): void {
        Http::fake(['hooks.example.test/*' => Http::response('ok')]);
        $hook = webhook();
        $old = $hook->secret;
        $new = $this->actingAs(admin())
            ->putJson("/api/admin/webhooks/{$hook->uuid}", ['rotate_secret' => true])
            ->json('data.secret');

        $signatures = function () use ($hook) {
            deliver(delivery($hook));
            $request = Http::recorded()->last()[0];
            preg_match('/^t=(\d+),(.+)$/', $request->header('Convoy-Signature')[0], $parts);

            return [(int) $parts[1], $request->body(), explode(',', $parts[2])];
        };
        $signer = app(WebhookSigner::class);

        [$time, $body, $sent] = $signatures();
        expect($sent)->toBe(['v1='.$signer->sign($new, $time, $body), 'v1='.$signer->sign($old, $time, $body)]);

        $this->travel(25)->hours();
        [$time, $body, $sent] = $signatures();
        expect($sent)->toBe(['v1='.$signer->sign($new, $time, $body)]);
    });
});

describe('the admin api', function (): void {
    beforeEach(function (): void {
        $admin = User::factory()->create(['is_root_admin' => true]);
        $this->token = app(CreateApplicationTokenService::class)->handle($admin, 'iac')->plainTextToken;
    });

    it('creates a webhook and shows its secret once', function (): void {
        $created = $this->withToken($this->token)
            ->postJson('/api/application/v1/webhooks', [
                'url' => 'https://billing.example.test/hooks',
                'events' => ['server.*', 'admin.user.created'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_enabled', true);

        expect($created->json('data.secret'))->toStartWith('whsec_');

        $this->withToken($this->token)
            ->getJson('/api/application/v1/webhooks/'.$created->json('data.uuid'))
            ->assertOk()
            ->assertJsonMissingPath('data.secret');
    });

    it('refuses a URL that leads to a private address', function (): void {
        fakeDns(['billing.example.test' => ['10.20.0.7']]);
        $hook = webhook();
        $save = fn (string $url) => $this->withToken($this->token)
            ->postJson('/api/application/v1/webhooks', ['url' => $url, 'events' => ['*']]);

        $save('https://billing.example.test/hooks')->assertJsonValidationErrorFor('url');
        $save('http://127.0.0.1:8006/')->assertJsonValidationErrorFor('url');
        $this->withToken($this->token)
            ->putJson("/api/application/v1/webhooks/{$hook->uuid}", ['url' => 'http://[::1]/'])
            ->assertJsonValidationErrorFor('url');

        config(['convoy.outbound.allowed_hosts' => '10.20.0.0/16']);
        $save('https://billing.example.test/hooks')->assertCreated();
    });

    it('keeps the other fields of a webhook with a private URL editable', function (): void {
        $hook = webhook(['*'], ['url' => 'http://10.0.0.5/hooks']);

        $this->withToken($this->token)
            ->putJson("/api/application/v1/webhooks/{$hook->uuid}", ['url' => $hook->url, 'is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.is_enabled', false);
    });

    it('refuses events nested in a list', function (): void {
        $this->withToken($this->token)
            ->postJson('/api/application/v1/webhooks', ['url' => 'https://billing.example.test/hooks', 'events' => [['*']]])
            ->assertJsonValidationErrorFor('events.0');
    });

    it('rejects an event that does not exist', function (): void {
        $this->withToken($this->token)
            ->postJson('/api/application/v1/webhooks', [
                'url' => 'https://billing.example.test/hooks',
                'events' => ['server.exploded'],
            ])
            ->assertJsonValidationErrorFor('events.0');
    });

    it('rotates the secret', function (): void {
        $hook = webhook();
        $old = $hook->secret;

        $response = $this->withToken($this->token)
            ->putJson("/api/application/v1/webhooks/{$hook->uuid}", ['rotate_secret' => true])
            ->assertOk();

        expect($response->json('data.secret'))->not->toBe($old)
            ->and($hook->fresh()->secret)->toBe($response->json('data.secret'));
    });

    it('hides a password in the URL, and keeps it when the URL is sent back', function (): void {
        $hook = webhook(['*'], ['url' => 'https://convoy:hunter2@hooks.example.test/in']);
        $shown = 'https://convoy:********@hooks.example.test/in';

        $this->withToken($this->token)
            ->getJson("/api/application/v1/webhooks/{$hook->uuid}")
            ->assertJsonPath('data.url', $shown);

        $this->withToken($this->token)
            ->putJson("/api/application/v1/webhooks/{$hook->uuid}", ['url' => $shown, 'description' => 'Billing'])
            ->assertOk();
        expect($hook->fresh()->url)->toBe('https://convoy:hunter2@hooks.example.test/in');

        $this->withToken($this->token)->deleteJson("/api/application/v1/webhooks/{$hook->uuid}")->assertNoContent();
        expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_WEBHOOK_DELETED)->sole()->properties['url'])->toBe($shown);
    });

    it('starts counting failures over for a new URL', function (): void {
        $hook = webhook(['*'], ['failed_attempts' => 9, 'failing_since' => now()]);

        $this->withToken($this->token)
            ->putJson("/api/application/v1/webhooks/{$hook->uuid}", ['url' => 'https://hooks.example.test/new'])
            ->assertOk()
            ->assertJsonPath('data.failing_since', null);
        expect($hook->fresh()->failed_attempts)->toBe(0);
    });

    it('shows one delivery', function (): void {
        $hook = webhook();
        $delivery = delivery($hook);

        $this->withToken($this->token)
            ->getJson("/api/application/v1/webhooks/{$hook->uuid}/deliveries/{$delivery->uuid}")
            ->assertOk()
            ->assertJsonPath('data.uuid', $delivery->uuid)
            ->assertJsonPath('data.next_attempt_at', null);
    });

    it('records only the fields an update changed, and never the secret', function (): void {
        $hook = webhook();

        $this->travel(5)->seconds();

        $this->withToken($this->token)
            ->putJson("/api/application/v1/webhooks/{$hook->uuid}", [
                'description' => 'Billing',
                'rotate_secret' => true,
            ])
            ->assertOk();

        $log = AuditLog::query()->forEvent(AuditEvent::ADMIN_WEBHOOK_UPDATED)->sole();

        expect($log->properties['changed'])->toBe(['description'])
            ->and($log->properties['secret_rotated'])->toBeTrue();
    });

    it('sends a test event to one webhook', function (): void {
        $hook = webhook(['server.backup.completed']);

        $this->withToken($this->token)
            ->postJson("/api/application/v1/webhooks/{$hook->uuid}/test")
            ->assertCreated()
            ->assertJsonPath('data.event', 'webhook.ping');

        // The test call itself is audited, which the webhook does not subscribe to.
        expect($hook->deliveries()->count())->toBe(1);
    });

    it('lists and redelivers deliveries', function (): void {
        $hook = webhook();
        $delivery = $hook->deliveries()->create([
            'event' => 'webhook.ping',
            'payload' => ['id' => 'x'],
            'status' => WebhookDeliveryStatus::FAILED,
        ]);

        $this->withToken($this->token)
            ->getJson("/api/application/v1/webhooks/{$hook->uuid}/deliveries")
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $delivery->uuid);

        $this->withToken($this->token)
            ->postJson("/api/application/v1/webhooks/{$hook->uuid}/deliveries/{$delivery->uuid}/redeliver")
            ->assertSuccessful()
            ->assertJsonPath('data.status', 'pending');

        Queue::assertPushed(DeliverWebhookJob::class);
    });

    it('does not redeliver through a webhook that does not own the delivery', function (): void {
        $hook = webhook();
        $other = webhook();
        $delivery = $other->deliveries()->create([
            'event' => 'webhook.ping',
            'payload' => [],
            'status' => WebhookDeliveryStatus::FAILED,
        ]);

        $this->withToken($this->token)
            ->postJson("/api/application/v1/webhooks/{$hook->uuid}/deliveries/{$delivery->uuid}/redeliver")
            ->assertNotFound();
    });

    it('keeps webhooks to the settings permission', function (): void {
        $this->actingAs(operator([AdminPermission::SERVERS_MANAGE]))
            ->getJson('/api/admin/webhooks')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $this->actingAs(operator([AdminPermission::SETTINGS_READ]))
            ->getJson('/api/admin/webhooks')
            ->assertOk();
    });
});
