<?php

namespace App\Http\Controllers\Admin;

use App\Data\Server\ServerAddressData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressVersion;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\Addresses\AddServerAddressesRequest;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\Address;
use App\Models\Server;
use App\Services\Servers\ServerNetworkService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * The addresses a server holds, changed after it was created.
 *
 * A change is saved at once and written to the guest by a queued network
 * sync: its firewall, its cloud-init config and its NIC. A guest without an
 * operating system yet gets them when it is built.
 */
class ServerAddressController
{
    public function __construct(
        private ServerNetworkService $networkService,
        private ConnectionInterface $connection,
    ) {}

    public function index(Server $server)
    {
        return ['data' => $this->held($server)];
    }

    public function store(AddServerAddressesRequest $request, Server $server)
    {
        $this->ensureSettled($server);

        /** @var array<int, int> $ids */
        $ids = array_map(intval(...), $request->validated('address_ids'));

        $added = $this->connection->transaction(function () use ($server, $ids) {
            $this->networkService->syncAddresses($server, [...$server->addresses()->pluck('id')->all(), ...$ids]);

            // The assignment only takes addresses that are still free, so one
            // another server took since the request was checked is skipped.
            $taken = $server->addresses()->whereIn('id', $ids)->count();
            if ($taken !== count($ids)) {
                throw RefusedException::conflict('address_taken', __('Another server took one of those addresses. Choose again.'));
            }

            return Address::query()->whereIn('id', $ids)->pluck('ip')->all();
        });

        Audit::record(AuditEvent::ADMIN_SERVER_ADDRESSES_ADDED, subject: $server, properties: ['addresses' => $added]);

        $this->applyToGuest($server);

        return ['data' => $this->held($server)];
    }

    /**
     * Makes this the address of its version that cloud-init configures.
     */
    public function primary(Server $server, Address $address)
    {
        $this->ensureSettled($server);

        $server->update([$address->version === AddressVersion::IPv4 ? 'primary_ipv4_address_id' : 'primary_ipv6_address_id' => $address->id]);

        Audit::record(AuditEvent::ADMIN_SERVER_PRIMARY_ADDRESS_CHANGED, subject: $server, properties: ['address' => $address->ip]);

        $this->applyToGuest($server);

        return ['data' => $this->held($server)];
    }

    public function destroy(Server $server, Address $address)
    {
        $this->ensureSettled($server);

        $this->connection->transaction(fn () => $this->networkService->syncAddresses(
            $server,
            $server->addresses()->whereKeyNot($address->id)->pluck('id')->all(),
        ));

        Audit::record(AuditEvent::ADMIN_SERVER_ADDRESS_REMOVED, subject: $server, properties: ['address' => $address->ip]);

        $this->applyToGuest($server);

        return ['data' => $this->held($server)];
    }

    /**
     * An install or a migration writes the guest's network from the addresses
     * it read when it started, and a migration holds addresses on the
     * destination for the ones the server has. A change in the middle would
     * be lost or leave the two out of step.
     */
    private function ensureSettled(Server $server): void
    {
        $refusal = match ($server->lifecycle) {
            ServerLifecycle::INSTALLING => __("The server is installing. Change its addresses once that's done."),
            ServerLifecycle::RESTORING_BACKUP => __("The server is restoring a backup. Change its addresses once that's done."),
            ServerLifecycle::MIGRATING => __("The server is migrating. Change its addresses once that's done."),
            ServerLifecycle::DELETING => __("The server is being deleted. Change its addresses once that's done."),
            default => null,
        };

        if ($refusal !== null) {
            throw RefusedException::conflict('server_busy', $refusal);
        }
    }

    private function applyToGuest(Server $server): void
    {
        // No guest to write to yet: the build configures it from the database.
        // A flagged server's guest may not be where Convoy thinks it is, and
        // its network sync refuses to run until the flag is cleared.
        if (! $server->hasGuest() || $server->placementInDoubt()) {
            return;
        }

        SyncNetworkSettingsJob::dispatch($server)->afterCommit();
    }

    /**
     * @return Collection<int, ServerAddressData>
     */
    private function held(Server $server): Collection
    {
        $server->refresh();

        return $server->addresses()->with('addressBlock')->orderBy('ip')->get()
            ->map(fn (Address $address): ServerAddressData => ServerAddressData::fromAddress($address, $server))
            ->sortBy(fn (ServerAddressData $address): array => [$address->version->value, $address->isPrimary ? 0 : 1])
            ->values();
    }
}
