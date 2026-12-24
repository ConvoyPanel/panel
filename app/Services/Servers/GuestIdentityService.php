<?php

namespace App\Services\Servers;

use App\Enums\Server\ProxmoxLock;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\UncheckedGuest;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\GuestMissingException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Address;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Support\MacAddress;
use App\Traits\HandlesProxmoxErrors;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

/**
 * Whether the guest at a server's VMID is the server's own.
 *
 * Every Proxmox call names a guest by its VMID, and a VMID is only a number: a guest deleted by
 * hand, a node that was reinstalled or a server that was never installed leaves it free, and
 * Proxmox gives it to the next VM. So before the panel stops, starts, deletes or overwrites a
 * guest, it compares the guest's SMBIOS UUID with the one recorded for the server.
 *
 * A server from before UUIDs were recorded has none. Then an address or a MAC address in the
 * guest's config has to be one the panel gave the server, and the UUID it has is recorded from
 * there on. Its name says nothing: customers choose their server's, and one could choose that of
 * the guest. The guest's own UUID is never changed for that: Windows ties its activation to it.
 *
 * A guest that can't be recognized is left alone and the server is flagged, until an
 * administrator says that it is the server's.
 */
class GuestIdentityService
{
    use HandlesProxmoxErrors;

    public function __construct(
        private ProxmoxConfigClient $configClient,
        private RecognizedGuests $recognized,
    ) {}

    /**
     * Whose guest it is. Only reads. Without a node and VMID, the server's recorded ones.
     *
     * On another node, one where another server is, or is moving to, is that server's whatever it
     * looks like: a copy of this server's VM that was imported as a server of its own looks the
     * same.
     *
     * @throws RequestException when Proxmox answers with an error other than "no such VM"
     * @throws ConnectionException when the node doesn't answer
     */
    public function identify(Server $server, ?Node $node = null, ?int $vmid = null): VmidOwner
    {
        $config = $this->config($server, $node, $vmid);

        if ($config === null) {
            return VmidOwner::NO_GUEST;
        }

        if ($node !== null || $vmid !== null) {
            return $this->isAnotherServers($server, $node ?? $server->node, $vmid ?? $server->vmid)
                ? VmidOwner::ANOTHER_GUEST
                : $this->compare($server, $config);
        }

        $owner = $this->unlessShared($server, $this->compare($server, $config));

        if ($owner === VmidOwner::THIS_SERVER) {
            $this->recognized->remember($server);
        }

        return $owner;
    }

    /**
     * The same, for a caller that has the guest's raw config.
     *
     * @param  array<string, mixed>  $config
     */
    public function compare(Server $server, array $config): VmidOwner
    {
        $uuid = self::uuidIn($config);

        if ($uuid !== null && $server->smbios_uuid !== null) {
            if ($uuid === Str::lower($server->smbios_uuid) || ($this->hasBackupsConfig($server) && $server->hasHadGuest($uuid))) {
                return VmidOwner::THIS_SERVER;
            }

            // Somebody may have changed the UUID of the server's own VM.
            return $this->resembles($server, $config) ? VmidOwner::UNKNOWN : VmidOwner::ANOTHER_GUEST;
        }

        // A guest without a UUID is usually one that is still being created or restored, which
        // has no address yet either.
        return $this->resembles($server, $config) ? VmidOwner::THIS_SERVER : VmidOwner::UNKNOWN;
    }

    /**
     * Before something that destroys or overwrites a guest: anything but a clear yes is refused.
     *
     * @throws GuestIdentityException unless the guest is the server's
     * @throws RequestException
     * @throws ConnectionException
     */
    public function assertOwn(Server $server, ?Node $node = null, ?int $vmid = null): void
    {
        $isBeingCreated = false;

        if ($node !== null || $vmid !== null) {
            $owner = $this->identify($server, $node, $vmid);
        } else {
            [$owner, $config] = $this->look($server);

            // One that is still being created settles by itself.
            $isBeingCreated = $owner === VmidOwner::UNKNOWN && ($config['lock'] ?? null) === ProxmoxLock::CREATE->value;

            if ($owner === VmidOwner::UNKNOWN && ! $isBeingCreated) {
                $this->flag($server);
            }

            $owner = $this->unlessShared($server, $owner);
        }

        if ($owner !== VmidOwner::THIS_SERVER) {
            throw new GuestIdentityException($owner, $vmid ?? $server->vmid, $isBeingCreated);
        }

        if ($node === null && $vmid === null) {
            $this->recognized->remember($server);
        }
    }

    /**
     * Before something that replaces the guest, such as a rebuild: the server's own, or none.
     *
     * @return bool Whether there is one.
     *
     * @throws GuestIdentityException when there is a guest that isn't the server's
     * @throws RequestException
     * @throws ConnectionException
     */
    public function assertReplaceable(Server $server): bool
    {
        try {
            $this->assertOwn($server);

            return true;
        } catch (GuestIdentityException $e) {
            if ($e->owner !== VmidOwner::NO_GUEST) {
                throw $e;
            }

            return false;
        }
    }

    /**
     * Before something that uses the guest without destroying anything, such as a power command.
     * One without a UUID gets the benefit of the doubt, and a missing guest is left for Proxmox to
     * report.
     *
     * {@see GuestIdentityGuard} asks this before every request that reaches the guest, so a
     * service only has to where it does something else first.
     *
     * @throws GuestIdentityException when the guest isn't recognized as the server's
     * @throws RequestException
     * @throws ConnectionException
     */
    public function assertNotReplaced(Server $server): void
    {
        $this->assertConfigNotReplaced($server, $this->config($server));
    }

    /**
     * The same, for the config of the guest at the server's VMID, or null when there is none.
     *
     * @param  ?array<string, mixed>  $config
     *
     * @throws GuestIdentityException
     */
    public function assertConfigNotReplaced(Server $server, ?array $config): void
    {
        $this->recognized->forget($server);
        $owner = $this->settle($server, $config);

        if ($this->isUnrecognized($server, $owner, $config)
            || ($owner === VmidOwner::UNKNOWN && $server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH)) {
            throw new GuestIdentityException($owner, $server->vmid);
        }

        if ($owner !== VmidOwner::NO_GUEST) {
            $this->recognized->remember($server);
        }
    }

    /**
     * Before showing what the guest does, such as its use of the CPU. That is read every few
     * seconds while somebody looks, so it goes by what the last look at the guest found. Where the
     * server's VM is gone, one with its VMID can be anybody's until the next poll compares it.
     *
     * @throws GuestIdentityException when the guest wasn't recognized as the server's
     * @throws GuestMissingException when there was none
     */
    public function assertNotFlagged(Server $server): void
    {
        if ($server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH) {
            throw new GuestIdentityException(VmidOwner::UNKNOWN, $server->vmid);
        }

        if ($server->flag_reason === ServerFlagReason::GUEST_MISSING) {
            throw new GuestMissingException($server);
        }
    }

    /**
     * Looks at the guest at the server's recorded VMID and keeps what it finds: records the UUID
     * of a guest that is the server's, and flags or unflags the server.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function check(Server $server): VmidOwner
    {
        return $this->look($server)[0];
    }

    /**
     * Records the guest's UUID for a server that has none, when the guest is the server's. Before
     * an operation after which the guest has to be recognized somewhere else, such as a migration.
     *
     * @return bool Whether the server has a UUID now.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function remember(Server $server): bool
    {
        if ($server->smbios_uuid === null) {
            $this->check($server);
        }

        return $server->smbios_uuid !== null;
    }

    /**
     * Takes the guest at the server's VMID as the server's, because an admin said it is. For a
     * guest Proxmox moved to another node, the one there.
     *
     * @throws GuestIdentityException when there is no guest, or it is another server's
     * @throws RequestException
     * @throws ConnectionException
     */
    public function accept(Server $server): void
    {
        $node = $this->flaggedNode($server);
        $config = $this->config($server, $node) ?? throw new GuestIdentityException(VmidOwner::NO_GUEST, $server->vmid);
        $uuid = self::uuidIn($config);

        if ($this->isTaken($server, $uuid)) {
            if ($this->isAnotherServers($server, $node ?? $server->node, $server->vmid)) {
                throw new GuestIdentityException(VmidOwner::ANOTHER_GUEST, $server->vmid);
            }

            // A copy that got the first server's UUID back, for example with a migration.
            $this->separate($server, $node);
        } elseif ($uuid === null) {
            // Nothing to recognize it by the next time, so it gets the server's.
            $this->configClient->setServer($server)->setNode($node ?? $server->node)
                ->unchecked(UncheckedGuest::GETS_ITS_UUID)
                ->update(['smbios1' => $server->smbiosConfig((string) ($config['smbios1'] ?? ''))]);
        } else {
            $server->forceFill(['smbios_uuid' => $uuid])->save();
        }

        if ($server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH) {
            $server->clearFlag();
        }
    }

    /**
     * Gives the server's guest a UUID of its own when it came with another server's, which a copy
     * of that server's VM does. The guest's config has it at once, and a guest that runs gets it
     * the next time it starts.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function separate(Server $server, ?Node $node = null): void
    {
        $config = $this->config($server, $node);
        $copied = self::uuidIn($config ?? []);

        if (! $this->isTaken($server, $copied)) {
            return;
        }

        $own = $server->smbios_uuid === null || $server->smbios_uuid === $copied
            ? Str::lower(Str::uuid()->toString())
            : $server->smbios_uuid;

        $this->configClient->setServer($server)->setNode($node ?? $server->node)
            ->unchecked(UncheckedGuest::GETS_ITS_UUID)
            ->update(['smbios1' => preg_replace('/(^|,)uuid=[^,]*/', '${1}uuid='.$own, (string) $config['smbios1'])], $config['digest'] ?? null);

        // Backups made before the guest started with the new one have the other.
        $server->rememberFormerGuest($copied);
        $server->forceFill(['smbios_uuid' => $own])->save();

        // A poll that looked before this didn't recognize it.
        if ($server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH) {
            $server->clearFlag();
        }
    }

    /** Whether another server has that UUID. */
    private function isTaken(Server $server, ?string $uuid): bool
    {
        return $uuid !== null && Server::query()->whereKeyNot($server->id)->where('smbios_uuid', $uuid)->exists();
    }

    /**
     * Whose the guest at the server's own VMID is when another server is on the same node with the
     * same VMID: nothing says which of the two. One on another node of the cluster has no guest,
     * because Proxmox has a VMID only once there.
     */
    private function unlessShared(Server $server, VmidOwner $owner): VmidOwner
    {
        $isShared = $owner === VmidOwner::THIS_SERVER && Server::query()
            ->whereKeyNot($server->id)
            ->where('node_id', $server->node_id)
            ->where('vmid', $server->vmid)
            ->exists();

        return $isShared ? VmidOwner::UNKNOWN : $owner;
    }

    /**
     * Whether another server is at that VMID, anywhere in the node's cluster, or is moving there.
     *
     * One that is there itself was imported: a panel restored in the middle of the move doesn't
     * know that it's over.
     */
    private function isAnotherServers(Server $server, Node $node, int $vmid): bool
    {
        return ! Server::isUniqueVmId($node, $vmid, except: $server)
            || (($server->node_id !== $node->id || $server->vmid !== $vmid) && ServerMigrationTransfer::query()
                ->unfinished()
                ->where('server_id', '!=', $server->id)
                ->where('destination_node_id', $node->id)
                ->where('destination_vmid', $vmid)
                ->exists());
    }

    /** The node of a flag raised about a guest that isn't on the server's own node. */
    private function flaggedNode(Server $server): ?Node
    {
        $name = $server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH
            ? $server->flag_properties['node'] ?? null
            : null;

        return $name === null || $name === $server->node->name || $server->node->cluster_id === null
            ? null
            : Node::query()->where('cluster_id', $server->node->cluster_id)->where('name', $name)->first();
    }

    /**
     * The UUID in a guest's config, in lowercase.
     *
     * @param  array<string, mixed>  $config
     */
    public static function uuidIn(array $config): ?string
    {
        $uuid = Str::match('/(?:^|,)uuid=([0-9a-fA-F-]{36})/', (string) ($config['smbios1'] ?? ''));

        return $uuid === '' ? null : Str::lower($uuid);
    }

    /**
     * @return array{VmidOwner, ?array<string, mixed>} whose guest it is, and its config
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function look(Server $server): array
    {
        $config = $this->config($server);

        return [$this->settle($server, $config), $config];
    }

    /**
     * Keeps what a guest's config says, see {@see check()}.
     *
     * @param  ?array<string, mixed>  $config
     */
    private function settle(Server $server, ?array $config): VmidOwner
    {
        $owner = $config === null ? VmidOwner::NO_GUEST : $this->compare($server, $config);

        if ($this->isUnrecognized($server, $owner, $config)) {
            $this->flag($server);
        } elseif ($owner !== VmidOwner::UNKNOWN) {
            $uuid = self::uuidIn($config ?? []);

            if ($uuid !== null && $server->smbios_uuid === null) {
                // Only the UUID: the caller may be in the middle of changing the server.
                $server->newQuery()->whereKey($server->getKey())->update(['smbios_uuid' => $uuid]);
                $server->forceFill(['smbios_uuid' => $uuid])->syncOriginalAttribute('smbios_uuid');
            }

            if ($server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH) {
                $server->clearFlag();
            }
        }

        return $owner;
    }

    /**
     * Whether there is a guest that isn't the server's, or that nothing says is. Not one without
     * a UUID, which has nothing to compare: Proxmox gives every VM one, so it is usually still
     * being created or restored for the server.
     *
     * @param  ?array<string, mixed>  $config
     */
    private function isUnrecognized(Server $server, VmidOwner $owner, ?array $config): bool
    {
        if (! in_array($owner, [VmidOwner::ANOTHER_GUEST, VmidOwner::UNKNOWN], true) || self::uuidIn($config ?? []) === null) {
            return false;
        }

        return $server->smbios_uuid !== null
            || (($config['lock'] ?? null) !== ProxmoxLock::CREATE->value && ! $this->hasBackupsConfig($server));
    }

    private function flag(Server $server): void
    {
        // Every other flag is about something that has to be dealt with first.
        if ($server->flagged_at !== null && $server->flag_reason !== ServerFlagReason::IDENTITY_MISMATCH) {
            return;
        }

        $properties = ['vmid' => $server->vmid, 'node' => $server->node->name];
        $server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, $properties);

        // The request that found it out may roll back everything it did, and the flag is how an
        // administrator hears of it.
        $server->getConnection()->afterRollBack(
            fn () => Server::query()->find($server->id)?->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, $properties),
        );
    }

    /**
     * A guest that was just restored has the UUID it had when the backup was taken, until the
     * server's settings are written back. The restore made sure that the server knows that one.
     */
    private function hasBackupsConfig(Server $server): bool
    {
        return $server->lifecycle === ServerLifecycle::RESTORING_BACKUP
            || $server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE;
    }

    /**
     * Whether the guest has one of the addresses or MAC addresses the panel gave the server.
     *
     * @param  array<string, mixed>  $config
     */
    private function resembles(Server $server, array $config): bool
    {
        $addresses = $server->addresses()->with('addressBlock')->get();

        foreach ($config as $key => $value) {
            if (! is_string($value) || preg_match('/^(ipconfig|net)\d+$/', (string) $key) !== 1) {
                continue;
            }

            foreach (explode(',', $value) as $field) {
                [$name, $setting] = array_pad(explode('=', $field, 2), 2, '');

                $isServers = $addresses->contains(fn (Address $address) => in_array($name, ['ip', 'ip6'], true)
                    ? self::isSameIp(Str::before($setting, '/'), $address->ip)
                    : $address->mac_address !== null && MacAddress::same($address->mac_address, $setting));

                if ($isServers) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isSameIp(string $one, string $other): bool
    {
        $packed = filter_var($one, FILTER_VALIDATE_IP) === false ? false : inet_pton($one);

        return $packed !== false && $packed === inet_pton($other);
    }

    /**
     * @return array<string, mixed>|null Null when the node has no such VM.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function config(Server $server, ?Node $node = null, ?int $vmid = null): ?array
    {
        $target = $server;

        if ($node !== null || $vmid !== null) {
            // Only what the URL is built from. Never saved.
            $target = clone $server;
            $target->vmid = $vmid ?? $server->vmid;
            $target->setRelation('node', $node ?? $server->node);
        }

        try {
            return $this->configClient->setServer($target)->unchecked(UncheckedGuest::COMPARED_BY_CALLER)->getRawConfig();
        } catch (RequestException $e) {
            if ($this->isNonexistentVMError($e)) {
                return null;
            }

            throw $e;
        }
    }
}
