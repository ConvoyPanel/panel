<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\ReadsFlagsInQuery;

class DeleteNodeRequest extends BaseApiRequest
{
    use ReadsFlagsInQuery;

    public function rules(): array
    {
        return [
            // Deletes the node's servers from Convoy with it.
            'force' => ['sometimes', 'boolean'],
        ];
    }
}
