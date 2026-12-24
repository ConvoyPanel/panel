<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Models\Node;
use App\Rules\Fqdn;
use App\Support\NodeAddress;

class TestNodeConnectionRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'name' => Node::$validationRules['name'],
            'should_verify_tls' => 'required|boolean',
            'fqdn' => [
                ...explode('|', Node::$validationRules['fqdn']),
                // The saved address is tested as it is. That it doesn't resolve is a result then.
                ...$this->input('fqdn') === $this->parameter('node', Node::class)->fqdn ? [] : [Fqdn::make()],
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['fqdn' => NodeAddress::normalize($this->input('fqdn'))]);
    }
}
