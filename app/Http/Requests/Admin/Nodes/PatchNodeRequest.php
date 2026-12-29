<?php

namespace App\Http\Requests\Admin\Nodes;

/** The fields of a node update that are given. The others stay as they are. */
class PatchNodeRequest extends UpdateNodeRequest
{
    public function rules(): array
    {
        return array_map(
            fn (array $rules): array => in_array('required', $rules, true) ? ['sometimes', ...$rules] : $rules,
            parent::rules(),
        );
    }
}
