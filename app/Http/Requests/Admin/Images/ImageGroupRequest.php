<?php

namespace App\Http\Requests\Admin\Images;

use App\Enums\ImageIcon;
use App\Http\Requests\BaseApiRequest;
use App\Rules\NoBidiControls;
use Illuminate\Validation\Rules\Enum;

class ImageGroupRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', new NoBidiControls],
            'description' => 'nullable|string|max:500',
            'icon' => ['nullable', new Enum(ImageIcon::class)],
            'is_admin_only' => 'required|boolean',
            // Lower first; ties sort by name. Left out, it stays where it is.
            'sort_order' => 'sometimes|integer|min:0|max:65535',
        ];
    }
}
