<?php

namespace App\Data\Webhook;

use App\Models\Webhook;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

class WebhookData extends Data
{
    public function __construct(
        public string $uuid,
        public ?string $description,
        /** A password in it is replaced by asterisks. */
        public string $url,
        /** @var list<string> */
        public array $events,
        public bool $isEnabled,
        /** Since when the receiver has refused or missed every attempt. Null unless three or more failed in a row. */
        public ?CarbonImmutable $failingSince,
        /** Until when deliveries are also signed with the secret before the last rotation. */
        public ?CarbonImmutable $previousSecretExpiresAt,
        public ?WebhookDeliveryData $latestDelivery,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
        /** Present once, on the response that created or rotated it. */
        public string|Optional $secret = new Optional,
    ) {}

    public static function fromModel(Webhook $webhook): self
    {
        return new self(
            uuid: $webhook->uuid,
            description: $webhook->description,
            url: $webhook->displayUrl(),
            events: $webhook->events ?? [],
            isEnabled: $webhook->is_enabled,
            failingSince: $webhook->isFailing() ? $webhook->failing_since : null,
            previousSecretExpiresAt: $webhook->previous_secret_expires_at?->isFuture() ? $webhook->previous_secret_expires_at : null,
            latestDelivery: $webhook->relationLoaded('latestDelivery') && $webhook->latestDelivery !== null
                ? WebhookDeliveryData::fromModel($webhook->latestDelivery)
                : null,
            createdAt: $webhook->created_at,
            updatedAt: $webhook->updated_at,
        );
    }

    public static function withSecret(Webhook $webhook): self
    {
        $data = self::fromModel($webhook);
        $data->secret = $webhook->secret;

        return $data;
    }
}
