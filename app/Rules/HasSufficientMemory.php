<?php

namespace App\Rules;

use App\Models\Node;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

class HasSufficientMemory implements DataAwareRule, ValidationRule
{
    protected array $data = [];

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $nodeId = $this->data['node_id'] ?? null;
        if (is_null($nodeId)) {
            return;
        }

        $node = Node::find($nodeId);
        if (! $node) {
            return;
        }

        $ceiling = $node->memoryCeiling();

        if ($value > $ceiling) {
            $fail(__('The node does not have enough memory available.'));

            return;
        }

        if ($node->servers()->sum('memory') + (int) $value > $ceiling) {
            $fail(__('The node has handed out all the memory its overallocation allows.'));
        }
    }
}
