<?php

namespace App\Services\Servers;

use App\Data\Server\Migration\AddressChangeData;
use App\Data\Server\Migration\PortChangeData;
use App\Data\Server\ServerAddressChangeData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\Server;
use App\Models\SystemActor;
use App\Notifications\ServerAddressesChanged;
use App\Services\Mail\MailConfigurator;
use Carbon\CarbonImmutable;

/**
 * Tells a server's owner that a move gave it other addresses or ports, by email
 * and on the server's page. Their DNS records and SSH settings still have the
 * old ones, and nothing else says so.
 */
class ServerAddressChangeService
{
    public function __construct(private MailConfigurator $mail) {}

    /**
     * @param  list<AddressChangeData>  $addresses
     * @param  list<PortChangeData>  $ports
     */
    public function record(Server $server, array $addresses, array $ports): void
    {
        if ($addresses === [] && $ports === []) {
            return;
        }

        $change = new ServerAddressChangeData(CarbonImmutable::now(), $addresses, $ports);

        $server->update(['address_change' => $this->since($server->address_change, $change)]);

        Audit::record(
            AuditEvent::SERVER_ADDRESSES_CHANGED,
            $server,
            [
                'addresses' => array_map(fn (AddressChangeData $address) => $address->toArray(), $addresses),
                'ports' => array_map(fn (PortChangeData $port) => $port->toArray(), $ports),
            ],
            SystemActor::instance(),
        );

        // Without a relay the queued message would fail on a worker with nobody watching.
        if ($this->mail->isConfigured()) {
            $server->user->notify((new ServerAddressesChanged($server, $change))->afterCommit());
        }
    }

    public function dismiss(Server $server): void
    {
        $server->update(['address_change' => null]);
    }

    /**
     * What the page shows after another move: what changed since the owner last
     * dismissed it, so an address the server only had for a day isn't named.
     */
    private function since(?ServerAddressChangeData $shown, ServerAddressChangeData $change): ?ServerAddressChangeData
    {
        if ($shown === null) {
            return $change;
        }

        $addresses = $this->chain(
            $shown->addresses,
            $change->addresses,
            fn (AddressChangeData $from, AddressChangeData $to): AddressChangeData => new AddressChangeData($to->version, $from->from, $to->to),
        );
        $ports = $this->chain(
            $shown->ports,
            $change->ports,
            fn (PortChangeData $from, PortChangeData $to): PortChangeData => new PortChangeData($to->protocol, $to->privatePort, $from->from, $to->to),
        );

        return $addresses === [] && $ports === []
            ? null
            : new ServerAddressChangeData($change->changedAt, $addresses, $ports);
    }

    /**
     * @template T of AddressChangeData|PortChangeData
     *
     * @param  list<T>  $shown
     * @param  list<T>  $changes
     * @param  \Closure(T, T): T  $join
     * @return list<T>
     */
    private function chain(array $shown, array $changes, \Closure $join): array
    {
        $earlier = collect($shown)->keyBy(fn (AddressChangeData|PortChangeData $change) => $change->to ?? "gone:{$change->from}");

        $joined = collect($changes)->map(function (AddressChangeData|PortChangeData $change) use ($earlier, $join) {
            $before = $earlier->pull($change->from);

            return $before === null ? $change : $join($before, $change);
        });

        return $earlier->concat($joined)
            ->reject(fn (AddressChangeData|PortChangeData $change): bool => $change->from === $change->to)
            ->values()
            ->all();
    }
}
