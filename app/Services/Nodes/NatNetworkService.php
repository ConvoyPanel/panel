<?php

namespace App\Services\Nodes;

use App\Actions\Ipam\GenerateAddressesAction;
use App\Data\Node\Network\NodeBridgeData;
use App\Enums\Activity\TaskStatus;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Network\SdnChangeFailedException;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Services\Anchor\GuestNetworkSettings;
use App\Services\Proxmox\Cluster\ProxmoxSdnClient;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Support\FailureReason;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use IPLib\Factory as IPFactory;
use IPLib\Range\RangeInterface;
use Throwable;

/**
 * Private NAT networks as Proxmox SDN Simple zones: one zone and one vnet per
 * network, both named after it and limited to one node, and a subnet with
 * SNAT so guests reach out through the node's own address.
 */
class NatNetworkService
{
    private const TASK_POLL_ATTEMPTS = 60;

    private const TASK_POLL_INTERVAL_US = 500_000;

    public function __construct(
        private ProxmoxSdnClient $sdn,
        private ProxmoxNetworkClient $network,
        private ProxmoxActivityClient $activity,
        private ConnectionInterface $connection,
        private GenerateAddressesAction $generateAddresses,
    ) {}

    /**
     * @param  array{port_forward_start?: ?int, port_forward_end?: ?int, port_forward_limit?: ?int, public_address?: ?string}  $forwarding
     *
     * @throws ValidationException
     * @throws SdnChangeFailedException
     * @throws Throwable
     */
    public function create(
        Node $node,
        string $name,
        RangeInterface $subnet,
        ?string $description,
        array $forwarding = [],
        bool $isIsolated = true,
    ): NetworkInterface {
        $this->sdn->setNode($node);

        $this->assertAvailable($node, $name, $subnet);

        $cidr = $subnet->toString();
        $gateway = $subnet->getStartAddress()->getNextAddress()->toString();

        $created = [];

        try {
            $this->sdn->createSimpleZone($name, $node->name);
            $created[] = 'zone';
            $this->sdn->createVnet($name, $name, $isIsolated);
            $created[] = 'vnet';
            $this->sdn->createSubnet($name, $cidr, $gateway, snat: true);
            $created[] = 'subnet';
            $this->applyAndWait($node);
        } catch (Throwable $e) {
            $this->rollBack($node, $name, $created);

            $this->refuseIsolationIfUnknown($e);

            throw $e instanceof SdnChangeFailedException
                ? $e
                : new SdnChangeFailedException($this->reason($e), $e);
        }

        return $this->connection->transaction(function () use ($node, $name, $subnet, $gateway, $description, $forwarding, $isIsolated) {
            $interface = $node->networkInterfaces()->create([
                'name' => $name,
                'description' => $description,
                'is_vlan_aware' => false,
                'sdn_zone' => $name,
                'is_isolated' => $isIsolated,
                'node_interfaces' => [$name],
                // On an Anchor that can't block yet it waits for one that can.
                'is_node_blocked' => $node->anchorCan(GuestNetworkSettings::CAPABILITY),
                'is_node_block_waiting' => ! $node->anchorCan(GuestNetworkSettings::CAPABILITY),
                ...$forwarding,
            ]);

            $pool = AddressBlockGroup::create([
                'name' => Str::limit("{$name} on {$node->name}", 40, ''),
                'nat_network_id' => $interface->id,
            ]);

            $block = $pool->addressBlocks()->create([
                'base_ip' => $subnet->getStartAddress()->toString(),
                'prefix_length_from' => $subnet->getNetworkPrefix(),
                'prefix_length_to' => 32,
                'gateway' => $gateway,
            ]);

            // A dense block hands out only addresses that have a row.
            $this->generateAddresses->execute($block);

            $pool->networkInterfaces()->attach($interface->id);

            return $interface;
        });
    }

    /**
     * Whether the network's servers can reach each other. It counts for each from its next start.
     *
     * @throws ValidationException
     * @throws SdnChangeFailedException
     */
    public function setIsolation(NetworkInterface $interface, bool $isIsolated): void
    {
        /** @var Node $node */
        $node = $interface->node;

        try {
            $this->sdn->setNode($node)->setVnetIsolation($interface->name, $isIsolated);
            $this->applyAndWait($node);
        } catch (Throwable $e) {
            $this->refuseIsolationIfUnknown($e);

            // So the change isn't applied later, with another one.
            rescue(fn () => $this->sdn->setVnetIsolation($interface->name, ! $isIsolated));

            throw $e instanceof SdnChangeFailedException
                ? $e
                : new SdnChangeFailedException($this->reason($e), $e);
        }

        $interface->update(['is_isolated' => $isIsolated]);
    }

    /**
     * Removes the SDN zone, vnet and subnet behind a NAT network, its pool,
     * and any other pool only it used.
     *
     * @throws SdnChangeFailedException
     */
    public function delete(NetworkInterface $interface): void
    {
        /** @var Node $node */
        $node = $interface->node;
        $zone = (string) $interface->sdn_zone;

        try {
            $this->sdn->setNode($node);

            if (in_array($zone, $this->sdn->getVnetNames(), true)) {
                foreach ($this->sdn->getSubnetIds($zone) as $subnet) {
                    $this->sdn->deleteSubnet($zone, $subnet);
                }
                $this->sdn->deleteVnet($zone);
            }

            if (in_array($zone, $this->sdn->getZoneNames(), true)) {
                $this->sdn->deleteZone($zone);
            }

            $this->applyAndWait($node);
        } catch (SdnChangeFailedException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new SdnChangeFailedException($this->reason($e), $e);
        }

        $this->connection->transaction(function () use ($interface) {
            $pools = $interface->addressBlockGroups()
                ->withCount('networkInterfaces')
                ->get()
                ->filter(fn (AddressBlockGroup $pool): bool => $pool->network_interfaces_count === 1)
                ->merge(AddressBlockGroup::query()->where('nat_network_id', $interface->id)->get())
                ->unique('id');

            $interface->delete();

            $pools->each(fn (AddressBlockGroup $pool) => $pool->delete());
        });
    }

    /**
     * @throws ValidationException
     * @throws RequestException
     * @throws ConnectionException
     */
    private function assertAvailable(Node $node, string $name, RangeInterface $subnet): void
    {
        $errors = [];

        if ($node->networkInterfaces()->where('name', $name)->exists()) {
            $errors['name'] = __('This node already has an interface with that name.');
        } elseif (
            in_array($name, $this->sdn->getZoneNames(), true)
            || in_array($name, $this->sdn->getVnetNames(), true)
        ) {
            $errors['name'] = __('Proxmox already has an SDN zone or vnet with that name.');
        }

        $bridges = $this->network->setNode($node)->getBridges();

        if ($bridges->contains(fn (NodeBridgeData $bridge): bool => $bridge->name === $name)) {
            $errors['name'] ??= __('This node already has a bridge with that name.');
        }

        $clash = $bridges->first(function (NodeBridgeData $bridge) use ($subnet) {
            $range = $bridge->cidr ? IPFactory::parseRangeString($bridge->cidr) : null;

            return $range !== null && $this->overlaps($range, $subnet);
        });

        if ($clash !== null) {
            $errors['cidr'] = __('This network overlaps :clash (:cidr).', ['clash' => $clash->name, 'cidr' => $clash->cidr]);
        } else {
            $block = AddressBlock::query()
                ->whereHas('addressBlockGroup.networkInterfaces', fn ($query) => $query->where('node_id', $node->id))
                ->get()
                ->first(fn (AddressBlock $block): bool => $this->overlaps(
                    IPFactory::parseRangeString("{$block->base_ip}/{$block->prefix_length_from}"),
                    $subnet,
                ));

            if ($block !== null) {
                $errors['cidr'] = __('This network overlaps :block, already in a pool on this node.', ['block' => "{$block->base_ip}/{$block->prefix_length_from}"]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function overlaps(?RangeInterface $a, RangeInterface $b): bool
    {
        if (! $a || $a->getAddressType() !== $b->getAddressType()) {
            return false;
        }

        return $a->containsRange($b) || $b->containsRange($a);
    }

    /**
     * @throws SdnChangeFailedException
     * @throws RequestException
     * @throws ConnectionException
     */
    private function applyAndWait(Node $node): void
    {
        $upid = $this->sdn->setNode($node)->apply();

        if ($upid === '') {
            return;
        }

        $this->activity->setNode($node);

        for ($poll = 0; $poll < self::TASK_POLL_ATTEMPTS; $poll++) {
            try {
                $task = $this->activity->getStatus($upid);
            } catch (Throwable) {
                $task = null;
            }

            if ($task !== null && $task->status !== TaskStatus::RUNNING) {
                $exit = $task->exitStatus;

                if (is_string($exit) && $exit !== '') {
                    throw new SdnChangeFailedException($exit);
                }

                return;
            }

            Sleep::usleep(self::TASK_POLL_INTERVAL_US);
        }

        throw new SdnChangeFailedException(__('the apply task was still running after 30 seconds.'));
    }

    /**
     * Best effort: a half-created zone left behind would block the name from
     * being used again.
     *
     * @param  list<string>  $created
     */
    private function rollBack(Node $node, string $name, array $created): void
    {
        try {
            if (in_array('subnet', $created, true)) {
                foreach ($this->sdn->getSubnetIds($name) as $subnet) {
                    $this->sdn->deleteSubnet($name, $subnet);
                }
            }
            if (in_array('vnet', $created, true)) {
                $this->sdn->deleteVnet($name);
            }
            if (in_array('zone', $created, true)) {
                $this->sdn->deleteZone($name);
            }
            if ($created !== []) {
                $this->sdn->apply();
            }
        } catch (Throwable $e) {
            Log::warning('Could not roll back a partly created NAT network.', [
                'node' => $node->id,
                'name' => $name,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @throws ValidationException when $e is a Proxmox VE that doesn't know the option */
    private function refuseIsolationIfUnknown(Throwable $e): void
    {
        if ($e instanceof RequestException && $e->response->json('errors.isolate-ports') !== null) {
            throw ValidationException::withMessages([
                'is_isolated' => __('Separating servers needs Proxmox VE 8.3 or later on this node. Update it, or let the servers reach each other.'),
            ]);
        }
    }

    private function reason(Throwable $e): string
    {
        if ($e instanceof RequestException && ! $e->isUnanswered()) {
            $errors = $e->response->json('errors');

            if (is_array($errors) && $errors !== []) {
                return collect($errors)->map(fn ($message, $field): string => "{$field}: ".trim((string) $message))->implode('; ');
            }

            return trim((string) ($e->response->json('message') ?? $e->response->reason()));
        }

        return (string) FailureReason::ofCall($e);
    }
}
