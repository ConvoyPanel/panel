<?php

namespace App\Http\Requests\Admin\Images;

use App\Http\Requests\BaseApiRequest;

class StoreImageUploadRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'file_name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
            // Optional. The panel computes the hash either way, and refuses the file when it isn't
            // this one.
            'sha256' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/i'],
        ];
    }
}
