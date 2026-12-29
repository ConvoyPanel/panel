<?php

namespace App\Services\Anchor;

use App\Enums\Anchor\PanelKeyStatus;
use App\Models\Node;
use App\Models\Relay;
use Illuminate\Support\Collection;

/**
 * Which key each enrolled node and relay has pinned, as their heartbeats last
 * said: what a rotation waits on, and what replacing the key cuts off.
 */
class PanelKeyInstallations
{
    /** @return Collection<int, Node|Relay> nodes by name, then relays by name */
    public function all(): Collection
    {
        /** @var Collection<int, Node|Relay> $installations */
        $installations = Node::query()
            ->whereNotNull('agent_uuid')
            ->whereNotNull('agent_enrolled_at')
            ->orderBy('display_name')
            ->get()
            ->toBase()
            ->concat(Relay::query()->whereNotNull('enrolled_at')->orderBy('name')->get());

        return $installations;
    }

    /** @return Collection<int, Node|Relay> */
    public function withStatus(PanelKeyStatus ...$statuses): Collection
    {
        return $this->all()
            ->filter(fn (Node|Relay $installation): bool => in_array($installation->anchorPanelKeyStatus(), $statuses, true))
            ->values();
    }

    /** @param  Collection<int, Node|Relay>  $installations */
    public static function names(Collection $installations): string
    {
        return $installations
            ->map(fn (Node|Relay $installation) => $installation->anchorName())
            ->implode(', ');
    }
}
