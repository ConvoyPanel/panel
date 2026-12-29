<?php

namespace App\Data\Server\Proxmox\Migration;

use Illuminate\Support\Arr;
use Spatie\LaravelData\Data;

/**
 * Why PVE will not send this guest to one particular member.
 */
class NodeMigrationBlockerData extends Data
{
    public function __construct(
        /** @var array<int, string> storage ids the destination does not have */
        public readonly array $unavailableStorages,
        /** @var array<int, string> HA resource ids ("<type>:<id>") holding it back */
        public readonly array $blockingHaResources,
        /** Whether Proxmox gave a reason other than its storages. */
        public readonly bool $hasOtherReason,
    ) {}

    public static function fromRaw(array $raw): self
    {
        return new self(
            unavailableStorages: array_values(Arr::get($raw, 'unavailable_storages') ?: []),
            blockingHaResources: collect(Arr::get($raw, 'blocking-ha-resources') ?: [])
                ->map(fn (array $resource): string => (string) Arr::get($resource, 'sid'))
                ->all(),
            hasOtherReason: collect($raw)->except('unavailable_storages')->contains(fn (mixed $reason) => filled($reason)),
        );
    }

    /**
     * What is left once the disks on these storages go to another one, or null
     * when nothing is.
     *
     * @param  list<string>  $storages
     */
    public function without(array $storages): ?self
    {
        $left = array_values(array_diff($this->unavailableStorages, $storages));

        return $left === [] && ! $this->hasOtherReason
            ? null
            : new self($left, $this->blockingHaResources, $this->hasOtherReason);
    }

    /** One line an operator can act on, or null when PVE gave no detail. */
    public function summary(): ?string
    {
        if ($this->unavailableStorages !== []) {
            return __('Storage :storages is not available there.', ['storages' => implode(', ', $this->unavailableStorages)]);
        }

        if ($this->blockingHaResources !== []) {
            return __('Held by HA rules on :resources.', ['resources' => implode(', ', $this->blockingHaResources)]);
        }

        return null;
    }
}
