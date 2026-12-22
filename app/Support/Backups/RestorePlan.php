<?php

namespace App\Support\Backups;

use Carbon\CarbonImmutable;

/**
 * What a restore has to do besides Proxmox's own part, worked out before anything on the guest
 * is touched and kept on the deployment until it is done.
 *
 * Proxmox replaces every disk whose slot is in the backup. It leaves the others on their
 * storage and lists them as `unused`, so a disk added after the backup survives if it isn't in
 * one of those slots.
 */
final readonly class RestorePlan
{
    /**
     * @param  list<array{slot: string, volume: string, config: string, disk_id: ?int, size: int, storage: string, detach: bool}>  $kept
     * @param  list<array{slot: string, storage: string, disk_id: ?int, size: int, primary: bool}>  $restored
     * @param  ?array{volume: string, storage: string, size: int}  $replaced
     * @param  ?array<string, mixed>  $firewall
     */
    public function __construct(
        // Disks added after the backup. `detach` marks one in a slot the backup also uses,
        // which has to leave the slot first or Proxmox deletes it.
        public array $kept,
        // Disks that come from the backup, at the size they should end up with. `disk_id` is
        // null for one the panel no longer lists.
        public array $restored,
        // The current system disk, when the backup's is in another slot. Proxmox then leaves
        // it behind instead of replacing it.
        public ?array $replaced,
        // When the backup was taken.
        public CarbonImmutable $takenAt,
        // The server's firewall rules, aliases and options from before.
        public ?array $firewall = null,
    ) {}

    /** @param  array<string, mixed>  $firewall */
    public function withFirewall(array $firewall): self
    {
        return new self($this->kept, $this->restored, $this->replaced, $this->takenAt, $firewall);
    }

    /** @return list<string> the slots to empty before the restore */
    public function slotsToDetach(): array
    {
        return array_values(array_map(
            fn (array $disk) => $disk['slot'],
            array_filter($this->kept, fn (array $disk) => $disk['detach']),
        ));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kept' => $this->kept,
            'restored' => $this->restored,
            'replaced' => $this->replaced,
            'taken_at' => $this->takenAt->toIso8601String(),
            'firewall' => $this->firewall,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self($data['kept'], $data['restored'], $data['replaced'] ?? null, CarbonImmutable::parse($data['taken_at']), $data['firewall'] ?? null);
    }
}
