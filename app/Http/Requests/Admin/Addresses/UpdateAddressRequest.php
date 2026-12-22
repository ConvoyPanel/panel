<?php

namespace App\Http\Requests\Admin\Addresses;

use App\Enums\Network\AddressState;
use App\Http\Requests\BaseApiRequest;
use App\Models\Address;
use App\Models\Server;
use App\Services\Addresses\AddressReachabilityService;

class UpdateAddressRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $reachability = app(AddressReachabilityService::class);

        return [
            // Only a reserved address carries a note; it says why the address is held.
            'note' => [
                'sometimes',
                'nullable',
                'string',
                'max:191',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (filled($value) && $this->parameter('address', Address::class)->state !== AddressState::Reserved) {
                        $fail(__('Only a reserved address can carry a note.'));
                    }
                },
            ],
            'server_id' => [
                ...Address::getRules()['server_id'],
                function (string $attribute, mixed $value, \Closure $fail) use ($reachability) {
                    // check that the address can be assigned to the server
                    if (! $value) {
                        return; // No server selected, so no validation needed
                    }

                    $address = $this->parameter('address', Address::class);

                    // A reserved address is fully locked — it must be unreserved before it can be
                    // assigned to a server.
                    if ($address->state === AddressState::Reserved) {
                        $fail(__('This address is reserved. Unreserve it before assigning it to a server.'));

                        return;
                    }

                    $server = Server::find($value);

                    if (! $server) {
                        return; // Server doesn't exist, other validation rules will catch this
                    }

                    if (! $reachability->isReachable($address, $server->node)) {
                        $fail(__("This address cannot be assigned to the server because the server's node does not have a network interface assigned to the address block group."));
                    }
                },
            ],
        ];
    }
}
