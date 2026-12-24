<?php

namespace App\Http\Requests\Admin\Servers;

use App\Http\Requests\BaseApiRequest;

class RemoveQueuedMigrationsRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'servers' => ['required', 'array', 'min:1', 'max:'.QueueMigrationsRequest::MAX_SERVERS],
            'servers.*' => ['uuid', 'distinct'],
        ];
    }
}
