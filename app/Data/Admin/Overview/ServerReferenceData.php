<?php

namespace App\Data\Admin\Overview;

use App\Data\Transformers\JsonObjectTransformer;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Models\Server;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

/** A server a notice on the dashboard names. */
class ServerReferenceData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        public ServerLifecycle $lifecycle,
        public ?ServerFlagReason $flagReason,
        /** @var array<string, mixed>|null */
        #[WithTransformer(JsonObjectTransformer::class)]
        public ?array $flagProperties,
    ) {}

    public static function fromModel(Server $server): self
    {
        return new self(
            id: $server->id,
            name: $server->name,
            lifecycle: $server->lifecycle,
            flagReason: $server->flag_reason,
            flagProperties: $server->flag_properties,
        );
    }
}
