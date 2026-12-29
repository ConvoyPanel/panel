<?php

namespace App\Services\Webhooks;

use App\Data\Audit\AuditLogData;
use App\Data\Server\Bandwidth\BandwidthUsageData;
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
use App\Providers\WebhookServiceProvider;
use App\Support\Webhooks\WebhookEvents;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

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
     * @param  ?CarbonInterface  $at  when it happened, if not now
     * @return Collection<int, WebhookDelivery>
     */
    public function dispatch(string $event, array $data, ?Webhook $only = null, ?CarbonInterface $at = null): Collection
    {
        $webhooks = $only !== null ? collect([$only]) : $this->subscribers($event);
        $at ??= now();

        return $webhooks->map(function (Webhook $webhook) use ($event, $data, $only, $at) {
            // The ID starts with the time, so that events of the same millisecond have an order too.
            $id = (string) Str::uuid7($at);

            $delivery = $webhook->deliveries()->make([
                'event' => $event,
                'payload' => [
                    'id' => $id,
                    'event' => $event,
                    'occurred_at' => $at->copy()->utc()->format('Y-m-d\TH:i:s.vP'),
                    'data' => $data,
                ],
                'status' => WebhookDeliveryStatus::PENDING,
            ]);
            $delivery->forceFill(['uuid' => $id])->save();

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
    public function notify(WebhookEvent $event, Server|Node $about, array $details = [], ?CarbonInterface $at = null): void
    {
        if ($this->subscribers($event->value)->isEmpty()) {
            return;
        }

        $this->dispatch($event->value, [...self::about($about), ...$details], at: $at);
    }

    /**
     * An audit entry, as the audit API shows it to an administrator, and the server or the account
     * it's about.
     */
    public function auditRecorded(AuditLog $log, ?CarbonInterface $at = null): void
    {
        if ($this->subscribers($log->event->value)->isNotEmpty()) {
            $subject = $log->subject;

            $this->dispatch($log->event->value, [
                ...AuditLogData::forStaff($log)->toArray(),
                ...($subject instanceof Server || $subject instanceof User ? self::about($subject) : []),
            ], at: $at);
        }

        $this->announce($log);
    }

    /** Some entries are one of the common events too. */
    private function announce(AuditLog $log): void
    {
        $event = match ($log->event) {
            // A migration has its own way of saying that it's done, see WebhookServiceProvider.
            AuditEvent::ADMIN_SERVER_REHOMED => isset($log->properties['disposition']) ? null : WebhookEvent::SERVER_MOVED,
            AuditEvent::SERVER_ADDRESSES_CHANGED => WebhookEvent::SERVER_ADDRESSES_CHANGED,
            AuditEvent::SERVER_BANDWIDTH_NEAR_LIMIT => WebhookEvent::BANDWIDTH_WARNING,
            AuditEvent::SERVER_BANDWIDTH_LIMIT_REACHED => WebhookEvent::BANDWIDTH_EXCEEDED,
            AuditEvent::ADMIN_NODE_UNREACHABLE => WebhookEvent::NODE_UNREACHABLE,
            AuditEvent::ADMIN_NODE_RECOVERED => WebhookEvent::NODE_RECOVERED,
            default => null,
        };

        if ($event === null || $this->subscribers($event->value)->isEmpty()) {
            return;
        }

        $subject = $log->subject;
        $properties = $log->properties->toArray();

        if ($subject instanceof Server) {
            $this->notify($event, $subject, match ($event) {
                WebhookEvent::SERVER_MOVED => ['node' => self::node($subject->node)],
                WebhookEvent::SERVER_ADDRESSES_CHANGED => Arr::only($properties, ['addresses', 'ports']),
                default => [
                    'bandwidth' => BandwidthUsageData::current($subject)->toArray(),
                    'penalty' => Arr::only($properties, ['action', 'rate']),
                ],
            });
        } elseif ($subject instanceof Node) {
            $this->notify($event, $subject, Arr::only($properties, ['code', 'message']));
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
        $common = self::commonEventOfBatch($event);

        if ($this->subscribers($event->value)->isNotEmpty()
            || ($common !== null && $this->subscribers($common[0]->value)->isNotEmpty())) {
            SendBatchWebhooksJob::dispatch($ids(), now()->toIso8601ZuluString('microsecond'))->afterCommit();
        }
    }

    /** One entry of {@see auditBatchRecorded()}. */
    public function batchedAuditRecorded(AuditLog $log, ?CarbonInterface $at): void
    {
        $this->auditRecorded($log, $at);

        $common = self::commonEventOfBatch($log->event);

        if ($common !== null && $log->subject instanceof Server) {
            $this->notify($common[0], $log->subject, $common[1], $at);
        }
    }

    /**
     * What a change to many servers is besides the audit event. It's made with one query, so none of
     * them says it was saved, as {@see WebhookServiceProvider} hears of a single one.
     *
     * @return ?array{WebhookEvent, array<string, mixed>}
     */
    private static function commonEventOfBatch(AuditEvent $event): ?array
    {
        return match ($event) {
            AuditEvent::ADMIN_SERVER_TAGS_UPDATED => [WebhookEvent::SERVER_UPDATED, ['changed' => ['tags']]],
            default => null,
        };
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
            'external_id' => $server->external_id,
            'name' => $server->name,
            'hostname' => $server->hostname,
            'user_id' => $server->user_id,
            'node_id' => $server->node_id,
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
            'external_id' => $user->external_id,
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
            ->filter(fn (array $events): bool => WebhookEvents::matches($events, $event))
            ->keys();

        return $ids->isEmpty() ? collect() : Webhook::query()->whereKey($ids)->get();
    }
}
