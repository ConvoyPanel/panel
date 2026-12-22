<?php

namespace App\Http\Requests\Admin\AddressBlocks;

use App\Enums\Network\AddressVersion;
use App\Http\Requests\Admin\AddressBlocks\Concerns\ValidatesBlockGeometry;
use App\Http\Requests\BaseApiRequest;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Rules\NoBidiControls;
use App\Support\IpAddress;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Arr;

class StoreAddressBlockRequest extends BaseApiRequest
{
    use ValidatesBlockGeometry;

    public function withValidator(Validator $validator): void
    {
        $version = AddressVersion::tryFrom($this->string('version')->toString());

        if ($version !== null) {
            $this->validateBlockGeometry($validator, $version);
        }

        $validator->after(function (Validator $validator) {
            $pool = $this->route('address_block_group');
            $refusal = $pool instanceof AddressBlockGroup
                ? $pool->natPoolRefusal(AddressBlockGroup::natBlocksFixed())
                : null;

            if ($refusal !== null) {
                $validator->errors()->add('base_ip', $refusal);
            }
        });
    }

    /**
     * Writes the addresses the way the database hands them back, so an IPv6
     * typed out in full compares equal to the same address stored short.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('base_ip')) {
            $this->merge(['base_ip' => IpAddress::normalize($this->input('base_ip'))]);
        }

        $this->merge(['gateway' => IpAddress::normalize($this->input('gateway'))]);
    }

    public function rules(): array
    {
        $rules = Arr::except(AddressBlock::getRules(), ['address_block_group_id']);
        $rules['name'][] = new NoBidiControls;

        // The block's version is derived from base_ip and never stored, but it stays a required
        // input: it is what the caller *meant* to create, and the rules below reject a base IP or
        // gateway of the other family rather than silently building a block of the wrong version.
        $rules['version'] = ['required', 'in:ipv4,ipv6'];

        // Override base_ip validation to ensure it matches the version (IPv4 or IPv6)
        $rules['base_ip'] = [
            'required',
            function (string $attribute, mixed $value, \Closure $fail) {
                $version = request()->input('version');

                if ($version === 'ipv4' && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $fail(__('The base IP must be a valid IPv4 address when version is IPv4.'));
                } elseif ($version === 'ipv6' && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $fail(__('The base IP must be a valid IPv6 address when version is IPv6.'));
                } elseif (! filter_var($value, FILTER_VALIDATE_IP)) {
                    $fail(__('The base IP must be a valid IP address.'));
                }
            },
        ];

        $rules['gateway'] = [
            'nullable',
            function (string $attribute, mixed $value, \Closure $fail) {
                if (empty($value)) {
                    return;
                }

                $version = request()->input('version');

                if ($version === 'ipv4' && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $fail(__('The gateway must be a valid IPv4 address when version is IPv4.'));
                } elseif ($version === 'ipv6' && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $fail(__('The gateway must be a valid IPv6 address when version is IPv6.'));
                } elseif (! filter_var($value, FILTER_VALIDATE_IP)) {
                    $fail(__('The gateway must be a valid IP address.'));
                }
            },
        ];

        return $rules;
    }
}
