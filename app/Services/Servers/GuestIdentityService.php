<?php

namespace App\Services\Servers;

use App\Enums\Server\ProxmoxLock;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Address;
use App\Models\Node;
use App\Models\Server;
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
 * A server from before UUIDs were recorded has none. Then the guest's name or an address in its
 * cloud-init config has to be the server's, and the UUID it has is recorded from there on. The
 * guest's own UUID is never changed for that: Windows ties its activation to it.
 */
class GuestIdentityService
{
    use HandlesProxmoxErrors;

    public function __construct(private ProxmoxConfigClient $configClient) {}

    /**
     * Whose guest it is. Only reads. Without a node and VMID, the server's recorded ones.
     *
     * @throws RequestException when Proxmox answers with an error other than "no such VM"
     * @throws ConnectionException when the node doesn't answer
     */
    public function identify(Server $server, ?Node $node = null, ?int $vmid = null): VmidOwner
    {
        $config = $this->config($server, $node, $vmid);

        return $config === null ? VmidOwner::NO_GUEST : $this->compare($server, $config);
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
            if ($uuid === Str::lower($server->smbios_uuid) || $this->hasBackupsConfig($server)) {
                return VmidOwner::THIS_SERVER;
            }

            // Somebody may have changed the UUID of the server's own VM.
            return $this->resembles($server, $config) ? VmidOwner::UNKNOWN : VmidOwner::ANOTHER_GUEST;
        }

        // A guest without a UUID is usually one that is still being created or restored, which
        // has no name or address yet either.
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
        if ($node !== null || $vmid !== null) {
            $owner = $this->identify($server, $node, $vmid);
        } else {
            [$owner, $config] = $this->look($server);

            // One that is still being created settles by itself.
            if ($owner === VmidOwner::UNKNOWN && ($config['lock'] ?? null) !== ProxmoxLock::CREATE->value) {
                $this->flag($server);
            }
        }

        if ($owner !== VmidOwner::THIS_SERVER) {
            throw new GuestIdentityException($owner, $vmid ?? $server->vmid);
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
     * A server without a recorded UUID gets the benefit of the doubt, and a missing guest is left
     * for Proxmox to report.
     *
     * @throws GuestIdentityException when the guest has another UUID than the server's
     * @throws RequestException
     * @throws ConnectionException
     */
    public function assertNotReplaced(Server $server): void
    {
        [$owner, $config] = $this->look($server);

        if ($this->isContradicted($server, $owner, $config)
            || ($owner === VmidOwner::UNKNOWN && $server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH)) {
            throw new GuestIdentityException($owner, $server->vmid);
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

        if ($uuid !== null && Server::query()->whereKeyNot($server->id)->where('smbios_uuid', $uuid)->exists()) {
            throw new GuestIdentityException(VmidOwner::ANOTHER_GUEST, $server->vmid);
        }

        if ($uuid === null) {
            // Nothing to recognize it by the next time, so it gets the server's.
            $this->configClient->setServer($server)->setNode($node ?? $server->node)
                ->update(['smbios1' => $server->smbiosConfig((string) ($config['smbios1'] ?? ''))]);
        } else {
            $server->forceFill(['smbios_uuid' => $uuid])->save();
        }

        if ($server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH) {
            $server->clearFlag();
        }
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
        $owner = $config === null ? VmidOwner::NO_GUEST : $this->compare($server, $config);

        if ($this->isContradicted($server, $owner, $config)) {
            $this->flag($server);
        } elseif ($owner !== VmidOwner::UNKNOWN) {
            $uuid = self::uuidIn($config ?? []);

            if ($uuid !== null && $server->smbios_uuid === null) {
                $server->forceFill(['smbios_uuid' => $uuid])->save();
            }

            if ($server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH) {
                $server->clearFlag();
            }
        }

        return [$owner, $config];
    }

    /**
     * Whether the guest has another UUID than the one recorded for the server, rather than there
     * being nothing to compare.
     *
     * @param  ?array<string, mixed>  $config
     */
    private function isContradicted(Server $server, VmidOwner $owner, ?array $config): bool
    {
        return in_array($owner, [VmidOwner::ANOTHER_GUEST, VmidOwner::UNKNOWN], true)
            && $server->smbios_uuid !== null
            && self::uuidIn($config ?? []) !== null;
    }

    private function flag(Server $server): void
    {
        // Every other flag is about something that has to be dealt with first.
        if ($server->flagged_at !== null && $server->flag_reason !== ServerFlagReason::IDENTITY_MISMATCH) {
            return;
        }

        $server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, [
            'vmid' => $server->vmid,
            'node' => $server->node->name,
        ]);
    }

    /**
     * A guest that was just restored has the UUID it had when the backup was taken, until the
     * server's settings are written back. It was compared before the restore.
     */
    private function hasBackupsConfig(Server $server): bool
    {
        return $server->lifecycle === ServerLifecycle::RESTORING_BACKUP
            || $server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE;
    }

    /**
     * Whether the guest has the server's name, one of its addresses or its MAC address.
     *
     * @param  array<string, mixed>  $config
     */
    private function resembles(Server $server, array $config): bool
    {
        if (Str::lower((string) ($config['name'] ?? '')) === Str::lower($server->hostname)) {
            return true;
        }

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
            return $this->configClient->setServer($target)->getRawConfig();
        } catch (RequestException $e) {
            if ($this->isNonexistentVMError($e)) {
                return null;
            }

            throw $e;
        }
    }
}
