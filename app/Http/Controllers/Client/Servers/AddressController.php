<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Ipam\IpamAddressData;
use App\Models\Address;
use App\Models\Server;
use Spatie\LaravelData\DataCollection;

class AddressController
{
    public function __invoke(Server $server)
    {
        $primaries = [$server->primary_ipv4_address_id, $server->primary_ipv6_address_id];

        $addresses = $server->addresses()->with('addressBlock')->orderBy('ip')->get()
            ->map(function (Address $address) use ($primaries) {
                $data = IpamAddressData::from($address);
                // Why staff reserved it, in their words and for them.
                $data->note = null;
                $data->isPrimary = in_array($address->id, $primaries, true);

                return $data;
            });

        return IpamAddressData::collect($addresses, DataCollection::class);
    }
}
