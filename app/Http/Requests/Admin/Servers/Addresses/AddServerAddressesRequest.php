<?php

namespace App\Http\Requests\Admin\Servers\Addresses;

use App\Enums\Network\AddressState;
use App\Http\Requests\BaseApiRequest;
use App\Models\Address;
use App\Models\Server;
use App\Services\Addresses\AddressReachabilityService;
use Closure;

class AddServerAddressesRequest extends BaseApiRequest
{
    public function rules(AddressReachabilityService $reachability): array
    {
        $server = $this->parameter('server', Server::class);

        return [
            'address_ids' => ['required', 'array', 'min:1', 'max:100'],
            'address_ids.*' => [
                'integer',
                'distinct',
                function (string $attribute, mixed $value, Closure $fail) use ($server, $reachability) {
                    $address = Address::with('addressBlock')->find($value);

                    if ($address === null) {
                        $fail('That address no longer exists.');

                        return;
                    }

                    if ($address->server_id === $server->id) {
                        $fail("{$address->ip} is already on this server.");
                    } elseif ($address->server_id !== null) {
                        $fail("{$address->ip} is in use by another server.");
                    } elseif ($address->state !== AddressState::Available) {
                        $fail("{$address->ip} is reserved.");
                    } elseif ($server->network_interface_id !== null
                        ? ! $reachability->isReachableVia($address, $server->network_interface_id, $server->vlan_tag)
                        : ! $reachability->isReachable($address, $server->node)) {
                        // The guest's NIC sits on one bridge, so an address
                        // from a pool that isn't on it would never route.
                        $fail($server->network_interface_id !== null
                            ? "{$address->ip} isn't in a pool on this server's network interface."
                            : "{$address->ip} isn't in a pool on this server's node.");
                    }
                },
            ],
        ];
    }
}
