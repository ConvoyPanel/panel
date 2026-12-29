<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Models\Node;
use App\Rules\Fqdn;
use App\Rules\NoBidiControls;
use App\Support\NodeAddress;
use App\Support\NodeTags;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

class UpdateNodeRequest extends BaseApiRequest
{
    public function rules(): array
    {
        // The Anchor identity and the cluster CA have their own paths: enrollment sets the
        // identity, and a changed CA is reviewed before it is trusted (`cluster-ca/approve`).
        $node = $this->parameter('node', Node::class);
        $rules = Arr::except(
            Node::getRulesForUpdate($node),
            ['agent_uuid', 'tls_ca'],
        );
        $rules['name'][] = new NoBidiControls;
        $rules['display_name'][] = new NoBidiControls;

        // Saving another setting still works while DNS is down.
        if ($this->input('fqdn', $node->fqdn) !== $node->fqdn) {
            $rules['fqdn'][] = Fqdn::make();
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('tags')) {
            $this->merge(['tags' => NodeTags::normalize($this->input('tags'))]);
        }

        if ($this->has('fqdn')) {
            $this->merge(['fqdn' => NodeAddress::normalize($this->input('fqdn'))]);
        }
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->hasAny(['memory', 'memory_overallocate'])) {
                    return;
                }

                $node = $this->parameter('node', Node::class);
                // multiply memory by memory_overallocate (which indicates how much you can go over) percentage
                $memory = intval($this->input('memory', $node->memory)) * ((intval(
                    $this->input('memory_overallocate', $node->memory_overallocate),
                ) / 100) + 1);

                if ($memory < $node->memory_allocated) {
                    $validator->errors()->add(
                        'memory',
                        __("The memory value is lower than what's allocated."),
                    );
                }
            },
        ];
    }
}
