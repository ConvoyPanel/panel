<?php

namespace App\Http\Requests\Admin;

use App\Enums\Admin\UpdateNoticeKind;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

class DismissUpdateNoticeRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::enum(UpdateNoticeKind::class)],
            // What the notice was about when it was dismissed: a newer one may have come out since.
            'version' => ['required', 'string', 'max:64', 'regex:/^\d+\./'],
            // The nodes a security update was for, so that another one brings it back.
            'nodes' => ['sometimes', 'array', 'max:1000'],
            'nodes.*' => ['integer'],
        ];
    }
}
