<?php

namespace App\Http\Requests\Admin\Users;

use App\Http\Requests\BaseApiRequest;
use App\Rules\PanelPath;

class CreateSignInLinkRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // The page the link opens, as a path such as `/servers/{uuid}`. Left out, it opens the
            // list of servers.
            'redirect' => ['nullable', 'string', 'max:2048', new PanelPath],
        ];
    }
}
