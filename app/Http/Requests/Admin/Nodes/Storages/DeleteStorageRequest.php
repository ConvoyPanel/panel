<?php

namespace App\Http\Requests\Admin\Nodes\Storages;

use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\ReadsFlagsInQuery;

class DeleteStorageRequest extends BaseApiRequest
{
    use ReadsFlagsInQuery;

    public function rules(): array
    {
        return [
            // Deletes the backups on the storage from Convoy with it. Their files stay.
            'delete_backups' => ['sometimes', 'boolean'],
        ];
    }
}
