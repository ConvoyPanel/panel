<?php

namespace App\Http\Requests\Admin\Servers;

use App\Http\Requests\BaseApiRequest;
use App\Support\NodeTags;

/**
 * Tags to add to and take off several servers at once. A server keeps the tags
 * that are in neither list.
 */
class UpdateServerTagsRequest extends BaseApiRequest
{
    public const MAX_SERVERS = 500;

    public function rules(): array
    {
        return [
            'servers' => ['required', 'array', 'min:1', 'max:'.self::MAX_SERVERS],
            'servers.*' => ['uuid', 'distinct'],
            ...NodeTags::rules('add'),
            ...NodeTags::rules('remove'),
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        foreach (['add', 'remove'] as $key) {
            if ($this->has($key)) {
                $this->merge([$key => NodeTags::normalize($this->input($key))]);
            }
        }
    }
}
