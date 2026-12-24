<?php

namespace App\Http\Requests\Admin\Servers;

use App\Http\Requests\BaseApiRequest;

class SuspendServerRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // Shown to the server's owner.
            'reason' => 'sometimes|nullable|string|max:500',
            // Whether to email the owner. Left out, nobody is emailed.
            'send_email' => 'sometimes|boolean',
        ];
    }
}
