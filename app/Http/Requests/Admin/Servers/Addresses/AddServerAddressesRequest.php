<?php

namespace App\Http\Requests\Admin\Servers\Addresses;

use App\Enums\Network\AddressState;
use App\Http\Requests\BaseApiRequest;
use App\Models\Address;
use App\Models\Server;
use App\Services\Addresses\AddressReachabilityService;
use App\Services\Nodes\UnmanagedGuestService;
use Closure;

class AddServerAddressesRequest extends BaseApiRequest
{
    public function rules(AddressReachabilityService $reachability, UnmanagedGuestService $unmanagedGuests): array
    {
        $server = $this->parameter('server', Server::class);

        return [
            'address_ids' => ['required', 'array', 'min:1', 'max:100'],
            'address_ids.*' => [
                'integer',
                'distinct',
                function (string $attribute, mixed $value, Closure $fail) use ($server, $reachability, $unmanagedGuests): void {
                    $address = Address::with('addressBlock')->find($value);

                    if ($address === null) {
                        $fail(__('That address no longer exists.'));

                        return;
                    }

                    if ($address->server_id === $server->id) {
                        $fail(__(':ip is already on this server.', ['ip' => $address->ip]));
                    } elseif ($address->server_id !== null) {
                        $fail(__(':ip is in use by another server.', ['ip' => $address->ip]));
                    } elseif ($address->state !== AddressState::Available) {
                        $fail(__(':ip is reserved.', ['ip' => $address->ip]));
                    } elseif ($server->network_interface_id !== null
                        ? ! $reachability->isReachableVia($address, $server->network_interface_id, $server->vlan_tag)
                        : ! $reachability->isReachable($address, $server->node)) {
                        // The guest's NIC sits on one bridge, so an address
                        // from a pool that isn't on it would never route.
                        $fail($server->network_interface_id !== null
                            ? __(":ip isn't in a pool on this server's network interface.", ['ip' => $address->ip])
                            : __(":ip isn't in a pool on this server's node.", ['ip' => $address->ip]));
                    } elseif (($guest = $unmanagedGuests->userOf($address)) !== null) {
                        $fail($guest->addressRefusal($address));
                    }
                },
            ],
        ];
    }
}
