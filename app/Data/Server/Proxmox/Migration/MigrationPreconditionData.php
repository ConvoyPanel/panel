<?php

namespace App\Data\Server\Proxmox\Migration;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Data;

/**
 * What the source node says about moving this guest, from
 * `GET /nodes/{node}/qemu/{vmid}/migrate`.
 *
 * PVE already knows which members have the guest's storages, whether a
 * passed-through device pins it in place, and which HA rules block it, so the
 * panel asks rather than re-deriving. Everything here is PVE's verdict;
 * Convoy's own address verdict is computed separately and layered on top.
 */
class MigrationPreconditionData extends Data
{
    public function __construct(
        /** @var array<int, string> node names PVE would accept */
        public readonly array $allowedNodes,
        /** @var array<string, NodeMigrationBlockerData> keyed by node name, refusals only */
        public readonly array $notAllowedNodes,
        /** @var array<int, string> passed-through devices that pin the guest in place */
        public readonly array $localResources,
        /** @var array<int, LocalDiskData> */
        public readonly array $localDisks,
        public readonly bool $isRunning,
    ) {}

    public static function fromRaw(array $raw): self
    {
        $allowed = array_values(Arr::get($raw, 'allowed_nodes') ?: []);

        return new self(
            allowedNodes: $allowed,
            notAllowedNodes: collect(Arr::get($raw, 'not_allowed_nodes') ?: [])
                // PVE 9.3 creates an entry for every member while it checks
                // it, so a node it accepts still shows up here as `{}`, next
                // to its name in `allowed_nodes`. Only an entry that says why
                // is a refusal, and a node PVE lists as allowed isn't refused
                // whatever its entry holds.
                ->filter(fn (mixed $reason, string|int $node): bool => self::givesReason($reason)
                    && ! in_array((string) $node, $allowed, true))
                ->map(fn (mixed $reason): NodeMigrationBlockerData => NodeMigrationBlockerData::fromRaw(is_array($reason) ? $reason : []))
                ->all(),
            localResources: array_values(Arr::get($raw, 'local_resources') ?: []),
            localDisks: collect(Arr::get($raw, 'local_disks') ?: [])
                ->map(fn (array $disk): LocalDiskData => LocalDiskData::fromRaw($disk))
                ->all(),
            isRunning: (bool) Arr::get($raw, 'running', false),
        );
    }

    /**
     * Whether a `not_allowed_nodes` entry holds anything. A key PVE adds in a
     * later release still counts: the refusal has no summary then, but the
     * node stays refused.
     */
    private static function givesReason(mixed $reason): bool
    {
        if (! is_array($reason)) {
            return filled($reason);
        }

        return collect($reason)->contains(fn (mixed $value) => filled($value));
    }

    /**
     * Why PVE refuses this node, or null when it doesn't. `allowed_nodes` is
     * optional in the API and absent on a single-member cluster, so a node is
     * refused only when its entry here gives a reason.
     */
    public function blockerFor(string $node): ?NodeMigrationBlockerData
    {
        return $this->notAllowedNodes[$node] ?? null;
    }

    /**
     * The volumes of CD drives that only this node has, the cloud-init drive
     * among them.
     *
     * @return list<string>
     */
    public function localMedia(): array
    {
        return collect($this->localDisks)
            ->filter(fn (LocalDiskData $disk): bool => $disk->isCdrom)
            ->map(fn (LocalDiskData $disk): string => $disk->volumeId)
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, string>
     */
    public function allowed(): Collection
    {
        return collect($this->allowedNodes);
    }
}
