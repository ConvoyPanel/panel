<?php

namespace App\Rules;

use App\Models\Node;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

class HasSufficientCPU implements DataAwareRule, ValidationRule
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

        if ($value > $node->cpu_count) {
            $fail(self::tooManyFor($node));

            return;
        }

        $ceiling = $node->cpuCeiling();
        if ($ceiling !== null && $node->servers()->sum('cpu') + (int) $value > $ceiling) {
            $fail(__('The node has handed out all the vCPUs its overallocation allows.'));
        }
    }

    /** Proxmox doesn't start a guest with more vCPUs than its node has threads. */
    public static function tooManyFor(Node $node): string
    {
        return __(':node has :count CPU threads, so a server there can have at most :count vCPUs.', [
            'node' => $node->display_name,
            'count' => $node->cpu_count,
        ]);
    }
}
