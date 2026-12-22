<?php

namespace App\Rules;

use App\Models\Storage;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The storage is available on the node. A storage of another node passes every other check
 * on it, and the build then writes to whatever this node has under the same name, or fails.
 */
class StorageBelongsToNode implements ValidationRule
{
    public function __construct(protected mixed $nodeId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // No node yet: `node_id` reports that itself.
        if (! is_numeric($this->nodeId) || ! is_numeric($value)) {
            return;
        }

        $isOnNode = Storage::query()
            ->whereKey((int) $value)
            ->whereHas('nodes', fn ($query) => $query->whereKey((int) $this->nodeId))
            ->exists();

        if (! $isOnNode) {
            $fail(__("The selected storage isn't on the server's node."));
        }
    }
}
