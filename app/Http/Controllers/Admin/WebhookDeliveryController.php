<?php

namespace App\Http\Controllers\Admin;

use App\Data\PaginationMeta;
use App\Data\Webhook\WebhookDeliveryData;
use App\Enums\Webhook\WebhookDeliveryStatus;
use App\Jobs\Webhooks\DeliverWebhookJob;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Sorts\SortsByExpression;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;

class WebhookDeliveryController
{
    public function index(Request $request, Webhook $webhook)
    {
        $deliveries = QueryBuilder::for($webhook->deliveries())
            ->allowedFilters([
                AllowedFilter::custom('status', FiltersExactTyped::enum(WebhookDeliveryStatus::class)),
                AllowedFilter::custom('event', FiltersExactTyped::text(
                    [...WebhookEvents::all(), WebhookEvents::PING],
                    __('This filter takes the name of an event, such as server.ready.'),
                )),
            ])
            ->defaultSort('-id')
            ->allowedSorts([
                'id',
                SortsByExpression::named('response_status', 'webhook_deliveries.response_status'),
                SortsByExpression::named('attempts', 'webhook_deliveries.attempts'),
                SortsByExpression::named('created_at', 'webhook_deliveries.created_at'),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($deliveries, WebhookDeliveryData::class);
    }

    public function show(Webhook $webhook, WebhookDelivery $delivery)
    {
        return WebhookDeliveryData::from($delivery);
    }

    /**
     * Sends the same delivery again: same id and body, freshly signed. A receiver that
     * de-duplicates on the id is safe to point this at. One still waiting for its next try is sent
     * now, and the tries it had left are replaced by six new ones.
     */
    public function redeliver(Webhook $webhook, WebhookDelivery $delivery)
    {
        $delivery->update([
            'status' => WebhookDeliveryStatus::PENDING,
            'error' => null,
            'next_attempt_at' => null,
            'round' => $delivery->round + 1,
        ]);

        dispatch((new DeliverWebhookJob($delivery))->byHand());

        return WebhookDeliveryData::from($delivery->fresh());
    }
}
