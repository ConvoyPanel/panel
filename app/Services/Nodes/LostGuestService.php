<?php

namespace App\Services\Nodes;

use App\Data\Server\GuestLocationData;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Models\Server;
use App\Models\UnmanagedGuest;
use App\Services\Servers\UnfinishedMigrationService;
use Illuminate\Support\Collection;

/**
 * Finds the VMs that can be the one of a server which isn't where Convoy has the server.
 *
 * A panel restored from a backup doesn't know how the moves since then ended, and somebody can move
 * or restore a VM in Proxmox. Restoring a backup of the server would then make a second copy. They
 * are recognized by the SMBIOS UUID among the ones that have no server
 * ({@see UnmanagedGuestService}), so nothing is asked of a node here. An old backup restored by hand
 * has the UUID too, so an administrator has to look which one is current, also when there is one.
 */
class LostGuestService
{
    public function __construct(private GuestStateCache $guestStates) {}

    /** Whether the server's VM wasn't at its node and VMID when that node last answered. */
    public function isLost(Server $server): bool
    {
        // Going on with its last migration puts it on the VM's node.
        if (UnfinishedMigrationService::isSwitchPending($server)) {
            return false;
        }

        if (in_array($server->flag_reason, [ServerFlagReason::GUEST_MISSING, ServerFlagReason::IDENTITY_MISMATCH], true)) {
            return true;
        }

        // A move that hasn't ended isn't flagged.
        return $server->lifecycle === ServerLifecycle::MIGRATING
            && ! $this->isPastUndoing($server)
            && ($guests = $this->guestStates->forNodeId($server->node_id)) !== null
            && ! isset($guests[$server->vmid]);
    }

    /** Whether the server's migration can only end on its new node, so that Convoy finishes it by itself. */
    public function isPastUndoing(Server $server): bool
    {
        $deployment = $server->deployments()->nonCompleted()->where('type', DeploymentType::MIGRATE)->latest('id')->first();

        return $deployment !== null && UnfinishedMigrationService::isPastPointOfNoReturn($deployment);
    }

    /**
     * The VMs with the UUIDs of the servers that lost theirs, by server ID.
     *
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, list<GuestLocationData>>
     */
    public function locate(Collection $servers): Collection
    {
        $lost = $servers->filter(fn (Server $server): bool => $server->smbios_uuid !== null && $this->isLost($server));

        if ($lost->isEmpty()) {
            return collect();
        }

        $guests = UnmanagedGuest::query()
            ->withoutServer()
            ->with('node')
            ->whereIn('smbios_uuid', $lost->pluck('smbios_uuid'))
            ->orderBy('id')
            ->get()
            ->groupBy('smbios_uuid');

        return $lost->mapWithKeys(fn (Server $server): array => [
            $server->id => array_values($guests->get($server->smbios_uuid, collect())
                ->map(fn (UnmanagedGuest $guest): GuestLocationData => new GuestLocationData(
                    nodeId: $guest->node_id,
                    nodeName: $guest->node->display_name,
                    vmid: $guest->vmid,
                    state: PowerState::tryFrom($this->guestStates->forNodeId($guest->node_id)[$guest->vmid] ?? ''),
                ))
                ->all()),
        ]);
    }

    /** The server that lost the VM with this UUID. */
    public function ownerOf(?string $uuid): ?Server
    {
        return $uuid === null
            ? null
            : Server::query()->where('smbios_uuid', $uuid)->get()->first($this->isLost(...));
    }
}
