<?php

namespace App\Services\Nodes;

use App\Data\Server\GuestLocationData;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Models\Server;
use App\Models\UnmanagedGuest;
use App\Services\Servers\UnfinishedMigrationService;
use Illuminate\Support\Collection;

/**
 * Finds the VM of a server that isn't where Convoy has the server.
 *
 * A panel restored from a backup doesn't know how the moves since then ended, and somebody can move
 * or restore a VM in Proxmox. Restoring a backup of the server would then make a second copy. The
 * VM is recognized by its SMBIOS UUID among the ones that have no server
 * ({@see UnmanagedGuestService}), so nothing is asked of a node here.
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
     * Where the VMs of the servers that lost theirs are, by server ID. Without the ones that aren't
     * found.
     *
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, GuestLocationData>
     */
    public function locate(Collection $servers): Collection
    {
        $uuids = $servers
            ->filter(fn (Server $server) => $server->smbios_uuid !== null && $this->isLost($server))
            ->pluck('smbios_uuid', 'id');

        if ($uuids->isEmpty()) {
            return collect();
        }

        $guests = UnmanagedGuest::query()
            ->withoutServer()
            ->with('node')
            ->whereIn('smbios_uuid', $uuids->values())
            ->get()
            ->keyBy('smbios_uuid');

        return $uuids
            ->map(fn (string $uuid) => $guests->get($uuid))
            ->filter()
            ->map(fn (UnmanagedGuest $guest) => GuestLocationData::fromModel($guest));
    }

    /** The server that lost the VM with this UUID. */
    public function ownerOf(?string $uuid): ?Server
    {
        return $uuid === null
            ? null
            : Server::query()->where('smbios_uuid', $uuid)->get()->first($this->isLost(...));
    }
}
