<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseApiRequest;
use App\Support\NodeTags;

class UpdateAnchorEnrollmentKeyRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $rules = NodeTags::rules();
        $rules['tags'] = ['present', ...array_diff($rules['tags'], ['sometimes'])];

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('tags')) {
            $this->merge(['tags' => NodeTags::normalize($this->input('tags'))]);
        }
    }

    /** @return list<string> */
    public function tags(): array
    {
        return $this->validated('tags') ?? [];
    }
}
