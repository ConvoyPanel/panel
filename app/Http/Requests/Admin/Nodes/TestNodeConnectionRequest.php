<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Models\Node;

class TestNodeConnectionRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'name' => Node::$validationRules['name'],
            'should_verify_tls' => 'required|boolean',
            'fqdn' => 'required|string',
        ];
    }
}
