<?php

namespace App\Actions\Server;

use App\Data\Server\Import\GuestImportPreviewData;
use App\Data\Server\Import\ImportAddressData;
use App\Data\Server\Import\ImportDiskData;
use App\Enums\Network\AddressOrigin;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressVersion;
use App\Enums\Server\AddressImportDecision;
use App\Enums\Server\AddressImportVerdict;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Service\Server\GuestImportRefusedException;
use App\Exceptions\Service\Server\GuestImportStaleException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\GuestImportService;
use App\Services\Servers\LeftoverGuestService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerNetworkService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

use function now;

/**
 * Turns a guest into a server, from the wizard's answers.
 *
 * Every answer is checked against a fresh read of the guest, so the import
 * either records the guest exactly as the admin reviewed it or doesn't happen:
 * a changed config is refused as stale, and an address without a valid
 * decision is a validation error. There are no half-imported servers and no
 * flags.
 *
 * The rows are written here, in one transaction. Bringing the guest in line
 * with them (removing what the admin chose to remove, then the usual network
 * sync) is FinishGuestImportJob's, after the transaction commits.
 *
 * The server takes over the guest's SMBIOS UUID, which is what Convoy tells its
 * guest from another one at the same VMID by (see GuestIdentityService). A copy
 * of another server's VM gets one of its own when the import is finished.
 *
 * When that other server lost the guest, its addresses are handed over here too,
 * so that they are never free in between.
 */
class ImportGuestAction
{
    public function __construct(
        private GuestImportService $import,
        private ServerCreationService $creation,
        private LeftoverGuestService $leftovers,
        private ServerNetworkService $network,
        private ConnectionInterface $connection,
    ) {}

    /**
     * @param  array{
     *     user_id: int,
     *     name: string,
     *     hostname: string,
     *     limits: array{bandwidth: int, speed_limit: ?int, backups: array{count: int, size: int}},
     *     digest: string,
     *     addresses: array<int, array{ip: string, decision: string, address_block_id?: ?int}>,
     *     remove_interfaces: array<int, string>,
     *     tags?: list<string>,
     * }  $input
     * @return array{server: Server, removedAddresses: array<int, string>, removedInterfaces: array<int, string>}
     *
     * @throws GuestImportRefusedException
     * @throws GuestImportStaleException
     * @throws ValidationException
     */
    public function execute(Node $node, int $vmid, array $input): array
    {
        return $this->leftovers->keepDuring($node, $vmid, fn (): array => $this->import($node, $vmid, $input));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{server: Server, removedAddresses: array<int, string>, removedInterfaces: array<int, string>}
     *
     * @throws GuestImportRefusedException
     * @throws GuestImportStaleException
     * @throws ValidationException
     */
    private function import(Node $node, int $vmid, array $input): array
    {
        $preview = $this->import->preview($node, $vmid);

        if ($preview->digest !== $input['digest']) {
            throw new GuestImportStaleException;
        }

        if ($preview->blockReason !== null) {
            throw new GuestImportRefusedException($preview->blockReason);
        }

        $interface = $this->interface($preview);
        $claims = $this->claims($preview, $interface, $input['addresses']);
        $this->checkInterfaces($preview, $input['remove_interfaces']);

        $removed = collect($preview->addresses)
            ->reject(fn (ImportAddressData $address): bool => isset($claims[$address->ip]))
            ->pluck('ip')
            ->values()
            ->all();

        $server = $this->connection->transaction(function () use ($node, $vmid, $input, $preview, $interface, $claims) {
            $boot = $preview->disks[0] ?? null;
            $uuid = $this->creation->generateUniqueUuidCombo();

            $server = Server::forceCreate([
                'uuid' => $uuid,
                'uuid_short' => substr($uuid, 0, 8),
                'user_id' => $input['user_id'],
                'node_id' => $node->id,
                'network_interface_id' => $interface?->id,
                'storage_id' => $boot?->storageId,
                'vmid' => $vmid,
                'hostname' => $input['hostname'],
                'name' => $input['name'],
                'description' => null,
                'tags' => $input['tags'] ?? [],
                'proxmox_tags_pending' => ($input['tags'] ?? []) !== [],
                // Already built. Nothing is going to install it.
                'lifecycle' => ServerLifecycle::READY,
                'cpu' => $preview->cpuCount,
                'memory' => $preview->memory,
                'disk' => $boot->size ?? 0,
                'backup_count_limit' => Arr::get($input, 'limits.backups.count'),
                'backup_size_limit' => Arr::get($input, 'limits.backups.size'),
                'bandwidth_limit' => Arr::get($input, 'limits.bandwidth'),
                'speed_limit' => Arr::get($input, 'limits.speed_limit'),
                'bandwidth_reset_day' => now()->day,
                'vlan_tag' => $preview->vlanTag,
                'smbios_uuid' => $this->identityOf($preview),
            ]);

            foreach ($preview->disks as $index => $disk) {
                /** @var ImportDiskData $disk */
                $server->disks()->create([
                    'storage_id' => $disk->storageId,
                    'size' => $disk->size,
                    'interface' => $disk->interface,
                    'is_primary' => $disk->isBoot,
                    'disk_index' => $index,
                ]);
            }

            $previous = $preview->previousServer === null ? null : Server::find($preview->previousServer->id);
            $held = collect($preview->addresses)
                ->filter(fn (ImportAddressData $address): bool => isset($claims[$address->ip]))
                ->map(fn (ImportAddressData $address): Address => $this->claim($server, $address, $claims[$address->ip], $previous))
                ->values();

            if ($previous !== null) {
                $this->network->keepPrimaryAddressesHeld($previous);
            }

            $server->forceFill([
                'primary_ipv4_address_id' => $held->first(fn (Address $address): bool => $address->version === AddressVersion::IPv4)?->id,
                'primary_ipv6_address_id' => $held->first(fn (Address $address): bool => $address->version === AddressVersion::IPv6)?->id,
            ])->save();

            return $server;
        });

        return [
            'server' => $server,
            'removedAddresses' => $removed,
            'removedInterfaces' => $preview->extraInterfaces,
        ];
    }

    /**
     * The guest's UUID, unless another server has it: a guest restored from another one's backup
     * can still have that one's, and so has a copy that a migration left. The job that finishes
     * the import gives it another one ({@see GuestIdentityService::separate()}).
     */
    private function identityOf(GuestImportPreviewData $preview): ?string
    {
        return $preview->smbiosUuid === null || Server::query()->where('smbios_uuid', $preview->smbiosUuid)->exists()
            ? null
            : $preview->smbiosUuid;
    }

    /**
     * The bridge as Convoy knows it. Verdicts are scoped to it, so an import
     * can't go ahead without it, and a tag Convoy would strip has to be kept.
     * Null for a guest without a network card, which has none to judge by.
     *
     * @throws ValidationException
     */
    private function interface(GuestImportPreviewData $preview): ?NetworkInterface
    {
        if ($preview->bridge === null) {
            return null;
        }

        $interface = $preview->networkInterfaceId === null ? null : NetworkInterface::find($preview->networkInterfaceId);

        if ($interface === null) {
            throw ValidationException::withMessages([
                'network_interface' => __('Add :bridge to :node first.', ['bridge' => $preview->bridge, 'node' => $preview->nodeName]),
            ]);
        }

        if ($preview->vlanTag !== null && ! $preview->isInterfaceVlanAware) {
            throw ValidationException::withMessages([
                'vlan_tag' => __('Mark :interface as VLAN-aware first, or the guest loses tag :vlan_tag.', ['interface' => $interface->name, 'vlan_tag' => $preview->vlanTag]),
            ]);
        }

        return $interface;
    }

    /**
     * Each claimed address and the block it lands in, keyed by IP. Every
     * address the guest uses needs a decision, and a claim has to be one the
     * verdict allows.
     *
     * @param  array<int, array{ip: string, decision: string, address_block_id?: ?int}>  $decisions
     * @return array<string, AddressBlock>
     *
     * @throws ValidationException
     */
    private function claims(GuestImportPreviewData $preview, ?NetworkInterface $interface, array $decisions): array
    {
        $byIp = collect($decisions)->keyBy('ip');
        $observed = collect($preview->addresses)->pluck('ip');
        $errors = [];

        foreach ($byIp->keys()->diff($observed) as $ip) {
            $errors['addresses'][] = __("The guest doesn't use :ip.", ['ip' => $ip]);
        }

        $claims = [];

        foreach ($preview->addresses as $address) {
            $decision = $byIp->get($address->ip);

            if ($decision === null) {
                $errors['addresses'][] = __('Choose what happens to :ip.', ['ip' => $address->ip]);

                continue;
            }

            if (AddressImportDecision::from($decision['decision']) === AddressImportDecision::Remove) {
                continue;
            }

            $block = $this->claimableBlock($interface, $address, $decision['address_block_id'] ?? null);

            if ($block === null) {
                $errors['addresses'][] = __(":ip can't be claimed as it stands. Fix it or remove it.", ['ip' => $address->ip]);

                continue;
            }

            $claims[$address->ip] = $block;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $claims;
    }

    private function claimableBlock(?NetworkInterface $interface, ImportAddressData $address, ?int $chosen): ?AddressBlock
    {
        if ($address->verdict === AddressImportVerdict::Ambiguous) {
            $candidates = collect($address->candidates)->pluck('id');

            return $chosen !== null && $candidates->contains($chosen)
                ? $this->import->blocksContaining($interface, $address->ip)->firstWhere('id', $chosen)
                : null;
        }

        if (! $address->verdict->claimsTheAddress() || $address->block === null) {
            return null;
        }

        return AddressBlock::find($address->block->id);
    }

    /**
     * Convoy models one NIC. Every NIC past `net0` goes, and the admin has to
     * have said so.
     *
     * @param  array<int, string>  $remove
     *
     * @throws ValidationException
     */
    private function checkInterfaces(GuestImportPreviewData $preview, array $remove): void
    {
        $missing = array_diff($preview->extraInterfaces, $remove);
        $unknown = array_diff($remove, $preview->extraInterfaces);

        if ($missing !== [] || $unknown !== []) {
            throw ValidationException::withMessages([
                'remove_interfaces' => $missing !== []
                    ? __('Confirm removing :missing.', ['missing' => implode(', ', $missing)])
                    : __('The guest has no :unknown.', ['unknown' => implode(', ', $unknown)]),
            ]);
        }
    }

    /**
     * @throws ValidationException when it isn't free, nor the server's that lost the guest
     */
    private function claim(Server $server, ImportAddressData $address, AddressBlock $block, ?Server $previous): Address
    {
        $row = Address::query()
            ->where('address_block_id', $block->id)
            ->where('ip', $address->ip)
            ->lockForUpdate()
            ->first();

        // In the block that the admin picked, or taken since the preview.
        if ($row !== null && $row->state !== AddressState::Available
            && ($previous === null || $this->import->addressesOf($previous)->whereKey($row->id)->doesntExist())) {
            throw ValidationException::withMessages([
                'addresses' => __(":ip can't be claimed as it stands. Fix it or remove it.", ['ip' => $address->ip]),
            ]);
        }

        if ($row === null) {
            $row = new Address;
            $row->address_block_id = $block->id;
            $row->ip = $address->ip;
            // The guest's own prefix when the block allows it, so the next
            // cloud-init write doesn't narrow a /24 to a /32.
            $row->prefix_length = $address->prefixLength >= $block->prefix_length_from
                && $address->prefixLength <= $block->prefix_length_to
                    ? $address->prefixLength
                    : $block->prefix_length_to;
            $row->origin = AddressOrigin::Imported;
        }

        $row->forceFill([
            'server_id' => $server->id,
            'state' => AddressState::Assigned,
            'state_reason' => null,
            'migration_deployment_id' => null,
            'observed_at' => now(),
        ])->save();

        return $row;
    }
}
