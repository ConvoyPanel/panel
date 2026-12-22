<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Models\Node;
use App\Rules\NoBidiControls;
use App\Support\NodeTags;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

class UpdateNodeRequest extends BaseApiRequest
{
    public function rules(): array
    {
        // The Anchor identity and the cluster CA have their own paths: enrollment sets the
        // identity, and a changed CA is reviewed before it is trusted (`cluster-ca/approve`).
        $rules = Arr::except(
            Node::getRulesForUpdate($this->parameter('node', Node::class)),
            ['agent_uuid', 'tls_ca'],
        );
        $rules['name'][] = new NoBidiControls;
        $rules['display_name'][] = new NoBidiControls;

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('tags')) {
            $this->merge(['tags' => NodeTags::normalize($this->input('tags'))]);
        }
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $node = $this->parameter('node', Node::class);
                // multiply memory by memory_overallocate (which indicates how much you can go over) percentage
                $memory = intval($this->input('memory')) * ((intval(
                    $this->input('memory_overallocate'),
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
