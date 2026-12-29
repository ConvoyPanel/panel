<?php

namespace App\Services\Proxmox\Server;

use App\Data\Image\ImageDiskData;
use App\Data\Server\Proxmox\Config\NetworkDeviceData;
use App\Data\Server\Proxmox\ServerStateData;
use App\Enums\Image\ImageDiskRole;
use App\Enums\Node\Access\RealmType;
use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\ImageVersion;
use App\Services\Images\OsProfiles;
use App\Services\Nodes\GuestStateCache;
use App\Services\Proxmox\ProxmoxClient;
use App\Services\Servers\PendingRestartService;
use Illuminate\Http\Client\ConnectionException;

class ProxmoxServerClient extends ProxmoxClient
{
    public function __construct(private GuestStateCache $guestStates) {}

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getState(): ServerStateData
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/qemu/{server}/status/current')
            ->json();

        $state = ServerStateData::fromRaw($this->getData($response));

        // Write-through: this is the only place in the app that reads one
        // guest's status live, so recording it here means no caller can forget
        // to. It is what keeps a server list -- which reads the cache and never
        // PVE -- from showing a stale badge in the minute after a power action,
        // and it costs one cache write on a request that just paid for a round
        // trip to Proxmox.
        $this->guestStates->observe($this->getServer(), $state->powerState);

        // For the same reason: a restart is over as soon as somebody sees the VM started again.
        if ($this->getServer()->pending_changes !== null) {
            app(PendingRestartService::class)->observe($this->getServer(), $state);
        }

        return $state;
    }

    /**
     * @return string Job UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    /**
     * Build the guest from an image version rather than cloning a template.
     *
     * A clone inherited every hardware setting from the template's own config,
     * which is why the panel never had to store any. There is nothing to
     * inherit here: the VM is assembled entirely from arguments, so this call
     * carries the whole profile and is the one place the definition's hardware
     * becomes a real machine.
     *
     * @param  array<string, string>  $volids  Import sources on the node, keyed by disk role.
     * @param  ?NetworkDeviceData  $networkDevice  The guest's NIC. Without one the guest has no network.
     * @return string Job UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function create(ImageVersion $version, array $volids, ?NetworkDeviceData $networkDevice = null): string
    {
        $server = $this->getServer();
        $definition = $version->definition;
        // What an operator changed on the server outlives a rebuild.
        $hardware = array_merge($definition->effectiveHardware(), $server->hardware_overrides ?? []);
        $storage = $server->storage->name;

        $bootSlot = $definition->bootDiskSlot();
        $system = $volids[ImageDiskRole::SYSTEM->value]
            ?? throw RefusedException::conflict('image_disk_missing', __('This image version has no system disk to import.'));

        // Settings the image itself carries, e.g. `discard`/`ssd` on a system
        // disk built on a thin-provisioned volume. Not the node's tuning, which
        // is composed here -- these describe the disk that was built, and
        // dropping them does not make the guest generic, it makes it wrong.
        $systemOptions = $this->diskOptions($version->systemDisk()->options ?? []);

        $payload = array_merge(OsProfiles::proxmoxKeys($hardware), [
            'vmid' => $server->vmid,
            'name' => $server->hostname,
            // Its own column, and passed explicitly: Proxmox derives the
            // cloud-init drive type from it, so it must not be left to whatever
            // happens to be in the profile blob.
            'ostype' => $definition->ostype,
            // Named from the first write, so a create whose answer got lost can be told from
            // another guest that has the VMID.
            'smbios1' => $server->smbiosConfig($hardware['smbios1'] ?? ''),
            'cores' => $server->cpu,
            'memory' => (int) ($server->memory / 1024 / 1024),

            // Size 0 means "take the source's size". The imported disk arrives
            // at the image's own virtual size and is grown to the plan
            // afterwards, because Proxmox can grow a disk and cannot shrink one.
            $bootSlot => "{$storage}:0,import-from={$system}{$systemOptions}",

            // Without this the guest can come up on an empty NIC or the
            // cloud-init drive; a clone used to inherit a boot order.
            'boot' => $hardware['boot'] ?? "order={$bootSlot}",
        ]);

        // Only OVMF images carry a varstore, and it is shipped verbatim rather
        // than regenerated: it holds the boot entry and the enrolled Secure
        // Boot keys, so a fresh one would leave Windows unbootable.
        if (isset($volids[ImageDiskRole::EFIVARS->value])) {
            $varstore = $version->diskSet()
                ->first(fn (ImageDiskData $disk): bool => $disk->role === ImageDiskRole::EFIVARS);

            // `efitype` is the only one with a sane fallback; the rest --
            // `pre-enrolled-keys`, `ms-cert` -- are the Secure Boot state the
            // image was sealed with, and inventing them is not an option.
            $payload['efidisk0'] = sprintf(
                '%s:0,import-from=%s%s',
                $storage,
                $volids[ImageDiskRole::EFIVARS->value],
                $this->diskOptions(array_merge(['efitype' => '4m'], $varstore->options ?? [])),
            );
        }

        // Allocated fresh, never imported: the image is generalized so nothing
        // is sealed to the TPM, and one shipped state volume would give every
        // guest built from the image the same endorsement key. That is why the
        // catalog carries `tpm` as hardware and ships no `tpmstate0` disk.
        if (filled($tpm = $hardware['tpm'] ?? null)) {
            $payload['tpmstate0'] = "{$storage}:0,version={$tpm}";
        }

        if ($networkDevice instanceof NetworkDeviceData) {
            [$deviceId, $deviceConfig] = $networkDevice->toProxmoxString();
            $payload[$deviceId] = $deviceConfig;
        }

        if (filled($cloudinitSlot = $hardware['cloudinit_slot'] ?? 'ide2')) {
            $payload[$cloudinitSlot] = "{$storage}:cloudinit";
        }

        $response = $this->unchecked(UncheckedGuest::NEW)->getHttpClientWithParams()
            ->post('/api2/json/nodes/{node}/qemu', $payload)
            ->json();

        return $this->getData($response);
    }

    /**
     * The trailing `,key=value` pairs of a `qm` disk argument.
     *
     * @param  array<string, string|int>  $options
     */
    private function diskOptions(array $options): string
    {
        return collect($options)
            ->reject(fn ($value) => blank($value))
            ->map(fn ($value, string $key): string => ",{$key}={$value}")
            ->implode('');
    }

    /**
     * Destroys the guest. `purge` also takes its VMID out of the backup jobs,
     * replication jobs and HA resources that name it, so a later guest given
     * the same VMID doesn't inherit them.
     *
     * Never with `destroy-unreferenced-disks`, which also destroys every disk
     * named for the VMID that the guest's config doesn't list: on a storage
     * shared with a node outside this one's cluster, that can be the disk of
     * another guest. It also makes Proxmox scan every storage, so one that is
     * offline would stop the deletion.
     *
     * The options go in the query string: Proxmox refuses a DELETE with a body
     * ("Unexpected content for method 'DELETE'").
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function delete()
    {
        $response = $this->getHttpClientWithParams()
            ->delete('/api2/json/nodes/{node}/qemu/{server}?purge=1')
            ->json();

        return $this->getData($response);
    }

    public function addUser(RealmType $realmType, string $userId, string $roleId)
    {
        $response = $this->getHttpClient()
            ->put('/api2/json/access/acl', [
                'path' => '/vms/'.$this->server->vmid,
                'users' => $userId.'@'.$realmType->value,
                'roles' => $roleId,
            ])
            ->json();

        return $this->getData($response);
    }
}
