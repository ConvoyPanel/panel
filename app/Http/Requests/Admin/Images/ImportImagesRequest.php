<?php

namespace App\Http\Requests\Admin\Images;

use App\Http\Requests\BaseApiRequest;

class ImportImagesRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'templates' => ['required', 'array', 'min:1', 'max:100'],
            'templates.*' => ['required', 'string', 'max:191'],
        ];
    }
}
