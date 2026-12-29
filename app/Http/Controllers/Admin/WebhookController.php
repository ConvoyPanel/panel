<?php

namespace App\Http\Controllers\Admin;

use App\Data\PaginationMeta;
use App\Data\Webhook\WebhookData;
use App\Data\Webhook\WebhookDeliveryData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Webhooks\WebhookRequest;
use App\Models\Sorts\SortsByExpression;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Http\Request;

class WebhookController
{
    /** Columns the audit log doesn't list as changed: a rotation has its own entry, the rest isn't an edit. */
    private const UNLISTED_CHANGES = ['secret', 'previous_secret', 'previous_secret_expires_at', 'failed_attempts', 'failing_since'];

    public function __construct(private WebhookDispatcher $dispatcher) {}

    /** Every event name a webhook can subscribe to. */
    /** @response array{data: list<string>} */
    public function events()
    {
        return ['data' => WebhookEvents::all()];
    }

    public function index(Request $request)
    {
        $webhooks = QueryBuilder::for(Webhook::query()->with('latestDelivery'))
            ->defaultSort('id')
            ->allowedSorts([
                'id',
                SortsByExpression::text('url', 'webhooks.url'),
                SortsByExpression::text('description', 'webhooks.description'),
                // Enabled first.
                SortsByExpression::named('is_enabled', 'not webhooks.is_enabled'),
                SortsByExpression::named(
                    'latest_delivery',
                    '(select max(created_at) from webhook_deliveries where webhook_deliveries.webhook_id = webhooks.id)',
                ),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($webhooks, WebhookData::class);
    }

    public function store(WebhookRequest $request)
    {
        $webhook = Webhook::create([
            'url' => $request->string('url')->toString(),
            'description' => $request->input('description'),
            'events' => array_values($request->input('events')),
            'is_enabled' => $request->boolean('is_enabled', true),
            'secret' => Webhook::generateSecret(),
            'created_by' => $request->user() instanceof User ? $request->user()->id : null,
        ]);

        Audit::record(
            AuditEvent::ADMIN_WEBHOOK_CREATED,
            subject: $webhook,
            properties: ['url' => $webhook->displayUrl(), 'events' => $webhook->events],
        );

        return WebhookData::withSecret($webhook);
    }

    public function show(Webhook $webhook)
    {
        return WebhookData::from($webhook->load('latestDelivery'));
    }

    public function update(WebhookRequest $request, Webhook $webhook)
    {
        $webhook->fill($request->safe()->only(['url', 'description', 'events', 'is_enabled']));

        $rotated = $request->boolean('rotate_secret');

        if ($rotated) {
            $webhook->rotateSecret();
        }

        // What its last address answered says nothing about the new one.
        if ($webhook->isDirty('url')) {
            $webhook->fill(['failed_attempts' => 0, 'failing_since' => null]);
        }

        $webhook->save();

        Audit::record(
            AuditEvent::ADMIN_WEBHOOK_UPDATED,
            subject: $webhook,
            properties: array_filter([
                'changed' => array_values(array_diff($webhook->getChangedAttributeNames(), self::UNLISTED_CHANGES)),
                'secret_rotated' => $rotated ?: null,
            ], fn ($value): bool => $value !== null),
        );

        $webhook->load('latestDelivery');

        return $rotated ? WebhookData::withSecret($webhook) : WebhookData::from($webhook);
    }

    public function destroy(Webhook $webhook)
    {
        Audit::record(
            AuditEvent::ADMIN_WEBHOOK_DELETED,
            subject: $webhook,
            properties: ['url' => $webhook->displayUrl()],
        );

        $webhook->delete();

        return response()->noContent();
    }

    /** Sends a `webhook.ping` to this webhook alone, whatever it subscribes to. */
    public function test(Webhook $webhook)
    {
        $delivery = $this->dispatcher->dispatch(
            WebhookEvents::PING,
            ['webhook' => ['uuid' => $webhook->uuid]],
            only: $webhook,
        )->sole();

        Audit::record(AuditEvent::ADMIN_WEBHOOK_TESTED, subject: $webhook);

        return WebhookDeliveryData::from($delivery->fresh());
    }
}
