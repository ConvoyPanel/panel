<?php

namespace App\Http\Requests\Admin\Servers;

use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\ReadsFlagsInQuery;

class DeleteServerRequest extends BaseApiRequest
{
    use ReadsFlagsInQuery;

    public function rules(): array
    {
        return [
            // Only takes the server out of Convoy. Its virtual machine stays in Proxmox.
            'no_purge' => ['sometimes', 'boolean'],
        ];
    }
}
