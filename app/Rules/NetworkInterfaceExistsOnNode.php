<?php

namespace App\Rules;

use App\Models\NetworkInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Refuses a NAT network that Proxmox no longer has: a server on it can't start. */
class NetworkInterfaceExistsOnNode implements ValidationRule
{
    /** @param  ?int  $current  The interface the server is on already, which can be saved again. */
    public function __construct(private ?int $current = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $interface = NetworkInterface::find($value);

        if ($interface?->is_missing && $interface->id !== $this->current) {
            $fail(__(':network is no longer in Proxmox on this node. Delete it and create the NAT network again.', ['network' => $interface->name]));
        }
    }
}
