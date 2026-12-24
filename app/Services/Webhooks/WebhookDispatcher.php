<?php

namespace App\Services\Webhooks;

use App\Data\Audit\AuditLogData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Webhook\WebhookDeliveryStatus;
use App\Enums\Webhook\WebhookEvent;
use App\Jobs\Webhooks\DeliverWebhookJob;
use App\Jobs\Webhooks\SendBatchWebhooksJob;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Webhooks\WebhookEvents;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Turns an event into one queued delivery per webhook subscribed to it.
 *
 * Deliveries are written in whatever transaction the event happened in and queued after it
 * commits, so an action that rolls back sends nothing, and the receiver never hears about a
 * server the panel then failed to save.
 */
class WebhookDispatcher
{
    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, WebhookDelivery>
     */
    public function dispatch(string $event, array $data, ?Webhook $only = null): Collection
    {
        $webhooks = $only !== null ? collect([$only]) : $this->subscribers($event);

        return $webhooks->map(function (Webhook $webhook) use ($event, $data, $only) {
            $delivery = $webhook->deliveries()->create([
                'event' => $event,
                'payload' => [],
                'status' => WebhookDeliveryStatus::PENDING,
            ]);

            // Written after the row exists so the body carries the delivery's own id, the one
            // a receiver de-duplicates on.
            $delivery->update(['payload' => [
                'id' => $delivery->uuid,
                'event' => $event,
                'occurredAt' => now()->toIso8601ZuluString(),
                'data' => $data,
            ]]);

            // One webhook in particular is a test somebody asked for.
            $job = new DeliverWebhookJob($delivery);
            dispatch($only === null ? $job : $job->byHand())->afterCommit();

            return $delivery;
        });
    }

    /**
     * One of the common events, with whom and what it's about.
     *
     * @param  array<string, mixed>  $details
     */
    public function notify(WebhookEvent $event, Server|Node $about, array $details = []): void
    {
        if ($this->subscribers($event->value)->isEmpty()) {
            return;
        }

        $this->dispatch($event->value, [...self::about($about), ...$details]);
    }

    /**
     * An audit entry, as the audit API shows it to an administrator, and the server or the account
     * it's about. Some entries are one of the common events too.
     */
    public function auditRecorded(AuditLog $log): void
    {
        if ($this->subscribers($log->event->value)->isNotEmpty()) {
            $subject = $log->subject;

            $this->dispatch($log->event->value, [
                ...AuditLogData::forStaff($log)->toArray(),
                ...($subject instanceof Server || $subject instanceof User ? self::about($subject) : []),
            ]);
        }

        // A migration has its own way of saying that it's done, see WebhookServiceProvider.
        if ($log->event === AuditEvent::ADMIN_SERVER_REHOMED
            && ! isset($log->properties['disposition'])
            && $log->subject instanceof Server
        ) {
            $this->notify(WebhookEvent::SERVER_MOVED, $log->subject, ['node' => self::node($log->subject->node)]);
        }
    }

    /**
     * The same for entries recorded together. Their deliveries are written by a job, because
     * there can be hundreds for every webhook.
     *
     * @param  Closure(): list<int>  $ids  the entries, asked for only when a webhook wants them
     */
    public function auditBatchRecorded(AuditEvent $event, Closure $ids): void
    {
        if ($this->subscribers($event->value)->isNotEmpty()) {
            SendBatchWebhooksJob::dispatch($ids())->afterCommit();
        }
    }

    /** @return array<string, mixed> */
    private static function about(Server|User|Node $subject): array
    {
        return match (true) {
            $subject instanceof Server => ['server' => self::server($subject), 'user' => self::user($subject->user)],
            $subject instanceof User => ['user' => self::user($subject)],
            $subject instanceof Node => ['node' => self::node($subject)],
        };
    }

    /**
     * What a webhook says about a server: enough for a receiver to find it again on its own side
     * without calling back, external id included.
     *
     * @return array<string, mixed>
     */
    public static function server(Server $server): array
    {
        return [
            'id' => $server->id,
            'uuid' => $server->uuid,
            'externalId' => $server->external_id,
            'name' => $server->name,
            'hostname' => $server->hostname,
            'userId' => $server->user_id,
            'nodeId' => $server->node_id,
            'lifecycle' => $server->lifecycle->value,
            'suspended' => $server->isSuspended(),
        ];
    }

    /**
     * The owner, whose external ID is the customer's in a billing system.
     *
     * @return ?array<string, mixed>
     */
    public static function user(?User $user): ?array
    {
        return $user === null ? null : [
            'id' => $user->id,
            'uuid' => $user->uuid,
            'externalId' => $user->external_id,
            'name' => $user->name,
            'email' => $user->email,
        ];
    }

    /** @return array<string, mixed> */
    public static function node(Node $node): array
    {
        return ['id' => $node->id, 'name' => $node->name, 'fqdn' => $node->fqdn];
    }

    /**
     * Every audit entry asks this, so the enabled webhooks' subscriptions are cached and the
     * full rows are only loaded for an event somebody wants.
     *
     * @return Collection<int, Webhook>
     */
    private function subscribers(string $event): Collection
    {
        /** @var array<int, list<string>> $subscriptions */
        $subscriptions = Cache::rememberForever(Webhook::CACHE_KEY, fn () => Webhook::query()
            ->where('is_enabled', true)
            ->pluck('events', 'id')
            ->map(fn ($events) => is_array($events) ? $events : (json_decode((string) $events, true) ?? []))
            ->all());

        $ids = collect($subscriptions)
            ->filter(fn (array $events) => WebhookEvents::matches($events, $event))
            ->keys();

        return $ids->isEmpty() ? collect() : Webhook::query()->whereKey($ids)->get();
    }
}
