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
        $addresses = $server->addresses()->with('addressBlock')->get();

        // Why staff reserved it, in their words and for them.
        $addresses->each(fn (Address $address) => $address->note = null);

        return IpamAddressData::collect($addresses, DataCollection::class);
    }
}
