<?php

namespace App\Data\Webhook;

use App\Data\Transformers\JsonObjectTransformer;
use App\Enums\Webhook\WebhookDeliveryStatus;
use App\Models\WebhookDelivery;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

class WebhookDeliveryData extends Data
{
    public function __construct(
        public string $uuid,
        public string $event,
        public WebhookDeliveryStatus $status,
        public int $attempts,
        /** When it's tried again. Null when it's waiting to be sent, and once it succeeded or failed. */
        public ?CarbonImmutable $nextAttemptAt,
        public ?int $responseStatus,
        public ?string $responseBody,
        public ?string $error,
        /** @var array<string, mixed> */
        #[WithTransformer(JsonObjectTransformer::class)]
        public array $payload,
        public ?CarbonImmutable $deliveredAt,
        public CarbonImmutable $createdAt,
    ) {}

    public static function fromModel(WebhookDelivery $delivery): self
    {
        return new self(
            uuid: $delivery->uuid,
            event: $delivery->event,
            status: $delivery->status,
            attempts: $delivery->attempts,
            nextAttemptAt: $delivery->next_attempt_at,
            responseStatus: $delivery->response_status,
            responseBody: $delivery->response_body,
            error: $delivery->error,
            payload: $delivery->payload ?? [],
            deliveredAt: $delivery->delivered_at,
            createdAt: $delivery->created_at,
        );
    }
}
