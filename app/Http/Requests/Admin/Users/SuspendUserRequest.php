<?php

namespace App\Http\Requests\Admin\Users;

use App\Http\Requests\BaseApiRequest;

class SuspendUserRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // Shown to the owner on each of their servers.
            'reason' => 'sometimes|nullable|string|max:500',
        ];
    }
}
