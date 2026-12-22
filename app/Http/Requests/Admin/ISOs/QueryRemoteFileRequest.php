<?php

namespace App\Http\Requests\Admin\ISOs;

use App\Http\Requests\BaseApiRequest;
use App\Rules\PublicUrl;

class QueryRemoteFileRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'link' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', new PublicUrl],
        ];
    }
}
