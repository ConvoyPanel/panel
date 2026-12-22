<?php

namespace App\Data\Server\PortForward;

use App\Enums\Network\PortForwardProtocol;
use App\Models\PortForward;
use App\Models\SystemActor;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Spatie\LaravelData\Data;

class PortForwardData extends Data
{
    public function __construct(
        public int $id,
        public PortForwardProtocol $protocol,
        public int $publicPort,
        public int $privatePort,
        public ?string $description,
        /** The node's agent left it out, so it doesn't work. */
        public bool $isRefused,
        /** What the agent said. Only for administrators. */
        public ?string $refusedReason,
    ) {}

    public static function fromModel(PortForward $forward): self
    {
        /** @var User|SystemActor|null $user */
        $user = Auth::user();
        // An application token signs in as the system.
        $isAdmin = $user instanceof SystemActor || ($user instanceof User && $user->isAdmin());

        return new self(
            id: $forward->id,
            protocol: $forward->protocol,
            publicPort: $forward->public_port,
            privatePort: $forward->private_port,
            description: $forward->description,
            isRefused: $forward->refused_reason !== null,
            refusedReason: $isAdmin ? $forward->refused_reason : null,
        );
    }
}
