<?php

namespace App\Data\Server\PortForward;

use App\Enums\Network\PortForwardProtocol;
use App\Models\PortForward;
use Spatie\LaravelData\Data;

class PortForwardData extends Data
{
    public function __construct(
        public int $id,
        public PortForwardProtocol $protocol,
        public int $publicPort,
        public int $privatePort,
        public ?string $description,
    ) {}

    public static function fromModel(PortForward $forward): self
    {
        return new self(
            id: $forward->id,
            protocol: $forward->protocol,
            publicPort: $forward->public_port,
            privatePort: $forward->private_port,
            description: $forward->description,
        );
    }
}
