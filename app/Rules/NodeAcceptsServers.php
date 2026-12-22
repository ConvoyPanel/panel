<?php

namespace App\Rules;

use App\Models\Node;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A node switched off for new servers is being drained: nothing new is created on it. */
class NodeAcceptsServers implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (Node::query()->whereKey($value)->where('is_accepting_servers', false)->exists()) {
            $fail(__("This node isn't taking new servers."));
        }
    }
}
