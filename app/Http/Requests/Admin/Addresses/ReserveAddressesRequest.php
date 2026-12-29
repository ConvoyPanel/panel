<?php

namespace App\Http\Requests\Admin\Addresses;

use App\Http\Requests\BaseApiRequest;
use App\Services\Addresses\BlockAddressParser;

class ReserveAddressesRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // Each an address, or a range such as `2001:db8::10-2001:db8::1f`.
            'addresses' => [
                'required',
                'list',
                'max:'.BlockAddressParser::MAX_UNITS,
                // One check over the list rather than an `addresses.*` rule, which is slow at this many.
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_array($value) && array_filter($value, fn (mixed $entry): bool => ! is_string($entry)) !== []) {
                        $fail(__('Each address must be text.'));
                    }
                },
            ],
            // Why they're held, for whoever finds them next.
            'note' => 'sometimes|nullable|string|max:191',
        ];
    }
}
