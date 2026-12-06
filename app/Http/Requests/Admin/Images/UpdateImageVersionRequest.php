<?php

namespace App\Http\Requests\Admin\Images;

use App\Http\Requests\BaseApiRequest;

/**
 * Retiring or restoring a version. Nothing else on a version can change, so
 * this does not ask for the version number or disks that publishing needs.
 */
class UpdateImageVersionRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'is_active' => 'required|boolean',
        ];
    }
}
