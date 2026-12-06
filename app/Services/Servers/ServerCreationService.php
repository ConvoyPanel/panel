<?php

namespace App\Services\Servers;

use App\Actions\Server\BuildServerAction;
use App\Enums\Network\AddressVersion;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\NextVMIDRetrievalException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Address\InsufficientAddressesException;
use App\Exceptions\Service\Server\Allocation\NoUniqueUuidComboException;
use App\Exceptions\Service\Server\Allocation\NoUniqueVmidException;
use App\Models\Address;
use App\Models\ImageDefinition;
use App\Models\Node;
use App\Models\Server;
use App\Services\Addresses\AddressAllocationService;
use App\Services\Proxmox\Node\ProxmoxAllocationClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

use function collect;
use function now;
use function substr;

/**
 * Class ServerCreationService
 */
class ServerCreationService
{
    public function __construct(
        private ServerNetworkService $networkService,
        private BuildServerAction $buildServerAction,
        private ProxmoxAllocationClient $allocationClient,
        private AddressAllocationService $addressAllocationService,
    ) {}

    /**
     * @throws NoUniqueVmidException
     * @throws NextVMIDRetrievalException
     * @throws NoUniqueUuidComboException
     * @throws InsufficientAddressesException
     * @throws RequestException
     * @throws ConnectionException
     * @throws Throwable
     */
    public function handle(array $data): Server
    {
        return DB::transaction(function () use ($data) {
            $uuid = $this->generateUniqueUuidCombo();
            $node = Node::find($data['node_id']);

            $addresses = collect();
            if (Arr::has($data, 'limits.addresses') && ! empty(Arr::get($data, 'limits.addresses'))) {
                $addresses = Address::findMany(Arr::get($data, 'limits.addresses'))->load('addressBlock');
            } else {
                $ipv4Count = (int) Arr::get($data, 'limits.addresses_ipv4_count', 0);
                $ipv6Count = (int) Arr::get($data, 'limits.addresses_ipv6_count', 0);
                if ($ipv4Count > 0 || $ipv6Count > 0) {
                    $addresses = $this->addressAllocationService->handle($data['limits']['network_interface_id'], $ipv4Count, $ipv6Count);
                }
            }

            // forceCreate (not create): uuid / uuid_short are $guarded, so plain
            // mass-assignment silently drops them and the NOT NULL uuid column
            // blows up. forceCreate assigns them while unguarded; save-time
            // validation is unchanged.
            $server = Server::forceCreate([
                'uuid' => $uuid,
                'uuid_short' => substr($uuid, 0, 8),
                'external_id' => Arr::get($data, 'external_id'),
                'user_id' => $data['user_id'],
                'node_id' => $node->id,
                'network_interface_id' => Arr::get($data, 'limits.network_interface_id'),
                'storage_id' => $data['storage_id'],
                'vmid' => $data['vmid'] ?? $this->generateUniqueVmId($node),
                'hostname' => $data['hostname'],
                'name' => $data['name'],
                'description' => Arr::get($data, 'description'),
                'lifecycle' => $data['deferred_os_selection'] ? ServerLifecycle::DEFERRED_OS_SELECTION : ServerLifecycle::INSTALLING,
                'cpu' => $data['limits']['cpu'],
                'memory' => $data['limits']['memory'],
                'disk' => $data['limits']['disk'],
                'primary_ipv4_address_id' => $addresses->firstWhere('version', AddressVersion::IPv4)?->id,
                'primary_ipv6_address_id' => $addresses->firstWhere('version', AddressVersion::IPv6)?->id,
                'backup_count_limit' => Arr::get($data, 'limits.backups.count'),
                'backup_size_limit' => Arr::get($data, 'limits.backups.size'),
                'bandwidth_limit' => Arr::get($data, 'limits.bandwidth'),
                'speed_limit' => Arr::get($data, 'limits.speed_limit'),
                // Anchor the monthly quota reset to today's day-of-month; a seam
                // Paymenter can later point at the real renewal date (see the plan §6).
                'bandwidth_reset_day' => now()->day,
                'vlan_tag' => Arr::get($data, 'limits.vlan_tag'),
            ]);

            // Mirror the primary disk into server_disks. Expand-first: the
            // servers.(storage_id, disk) columns remain authoritative for the
            // clone; this row is what the disk-oriented usage aggregation and
            // (later) secondary disks build on.
            $server->disks()->create([
                'storage_id' => $server->storage_id,
                'size' => $data['limits']['disk'],
                'interface' => null,
                'is_primary' => true,
                'disk_index' => 0,
            ]);

            // Secondary/data disks, each on its own storage. interface is null
            // until the build allocates them (AllocationService::syncDisks).
            foreach (array_values(Arr::get($data, 'limits.disks', [])) as $index => $disk) {
                $server->disks()->create([
                    'storage_id' => $disk['storage_id'],
                    'size' => $disk['size'],
                    'interface' => null,
                    'is_primary' => false,
                    'disk_index' => $index + 1,
                ]);
            }

            if ($addresses->isNotEmpty()) {
                $this->networkService->syncAddresses($server, $addresses->pluck('id')->all());
            }

            if (! $data['deferred_os_selection']) {
                $definition = filled($imageUuid = Arr::get($data, 'image_uuid'))
                    ? ImageDefinition::where('uuid', $imageUuid)->first()
                    : null;

                $version = $definition?->latestVersion();

                // The server keeps the answer too, since deployment history is pruned.
                $server->update([
                    'image_definition_id' => $definition?->id,
                    'image_version_id' => $version?->id,
                ]);

                $deployment = $server->deployments()->create([
                    // Both are recorded: the definition is what was chosen, the
                    // version is what the server was actually built from. A
                    // later rebuild of that image cannot rewrite this answer.
                    'image_definition_id' => $definition?->id,
                    'image_version_id' => $version?->id,
                    'type' => $data['should_create_vm'] ? DeploymentType::INSTALL : DeploymentType::IMPORT,
                    'status' => DeploymentStatus::PENDING,
                    'should_start_on_completion' => $data['should_start_on_completion'],
                    'requested_at' => now(),
                ]);

                $sshKeys = implode("\n", Arr::get($data, 'ssh_keys') ?? []);

                $this->buildServerAction->execute(
                    $deployment,
                    Arr::get($data, 'account_password'),
                    Arr::get($data, 'provisioner_fields') ?? [],
                    $sshKeys === '' ? null : $sshKeys,
                );
            }

            return $server;
        });
    }

    /**
     * @throws NoUniqueVmidException
     * @throws NextVMIDRetrievalException
     */
    public function generateUniqueVmId(Node $node): int
    {
        $vmid = $this->allocationClient->setNode($node)->getNextVMID();
        $attempts = 0;

        while (true) {
            // Check uniqueness in our database
            if (Server::isUniqueVmId($node, $vmid)) {
                // Check uniqueness in Proxmox
                if ($this->allocationClient->isVMIDAvailable($vmid)) {
                    break;
                }

                $vmid++;
            } else {
                $vmid++;
            }

            if ($attempts++ > 10) {
                throw new NoUniqueVmidException;
            }
        }

        return $vmid;
    }

    /**
     * @throws NoUniqueUuidComboException
     */
    public function generateUniqueUuidCombo(): string
    {
        $uuid = Str::uuid()->toString();
        $short = substr($uuid, 0, 8);
        $attempts = 0;

        while (! Server::isUniqueUuidCombo($uuid, $short)) {
            $uuid = Str::uuid()->toString();
            $short = substr($uuid, 0, 8);

            if ($attempts++ > 10) {
                throw new NoUniqueUuidComboException;
            }
        }

        return $uuid;
    }
}
