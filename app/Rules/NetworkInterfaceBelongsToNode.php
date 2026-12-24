<?php

namespace App\Rules;

use App\Models\NetworkInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class NetworkInterfaceBelongsToNode implements ValidationRule
{
    public function __construct(protected ?int $nodeId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // No node yet: the field that chooses it reports that itself.
        if (is_null($this->nodeId)) {
            return;
        }

        if (! NetworkInterface::where('id', $value)->where('node_id', $this->nodeId)->exists()) {
            $fail(__('The selected network interface does not belong to the specified node.'));
        }
    }
}
