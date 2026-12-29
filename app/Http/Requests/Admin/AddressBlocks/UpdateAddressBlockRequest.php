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

class UpdateAddressBlockRequest extends BaseApiRequest
{
    use ValidatesBlockGeometry;

    public function withValidator(Validator $validator): void
    {
        /** @var AddressBlock $addressBlock */
        $addressBlock = $this->parameter('address_block', AddressBlock::class);

        // Version is immutable on update, so the block's own value is authoritative.
        $this->validateBlockGeometry($validator, $addressBlock->version);

        // A NAT network's block is its subnet in Proxmox. Its name and
        // description can still change; nothing that moves the range can.
        $validator->after(function (Validator $validator) use ($addressBlock): void {
            $refusal = $addressBlock->addressBlockGroup->natPoolRefusal(AddressBlockGroup::natBlocksFixed());

            if ($refusal === null) {
                return;
            }

            $changed = collect(['base_ip', 'prefix_length_from', 'prefix_length_to', 'gateway'])
                ->first(fn (string $field) => $this->has($field) && (in_array($field, ['base_ip', 'gateway'], true)
                    ? ! IpAddress::same($this->input($field), $addressBlock->{$field})
                    : (int) $this->input($field) !== (int) $addressBlock->{$field}));

            if ($changed !== null) {
                $validator->errors()->add($changed, $refusal);
            }
        });

        // Two blocks from before this was checked can still be renamed.
        if (
            ! IpAddress::same($this->input('base_ip'), $addressBlock->base_ip)
            || $this->input('prefix_length_from') != $addressBlock->prefix_length_from
        ) {
            $this->validateNoOverlap($validator, $addressBlock->addressBlockGroup, $addressBlock);
        }
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeBlockAddresses();
    }

    public function rules(): array
    {
        $rules = Arr::except(AddressBlock::getRules(), ['address_block_group_id']);
        $rules['name'][] = new NoBidiControls;

        // Get the address block from the route
        /** @var AddressBlock $addressBlock */
        $addressBlock = $this->parameter('address_block', AddressBlock::class);

        // Check if any addresses are attached to servers
        $hasAttachedAddresses = $addressBlock->addresses()->whereNotNull('server_id')->exists();

        // Add validation for critical fields that can't be changed if IPs are attached to servers
        $criticalFieldValidation = function (string $attribute, mixed $value, \Closure $fail) use ($addressBlock, $hasAttachedAddresses): void {
            $unchanged = $attribute === 'base_ip'
                ? IpAddress::same($value, $addressBlock->base_ip)
                : $value == $addressBlock->{$attribute};

            // If the value is changing and there are attached addresses, fail validation
            if (! $unchanged && $hasAttachedAddresses) {
                $fail(__('The :attribute cannot be changed because some IP addresses are attached to servers.'));
            }
        };

        // Override base_ip validation to ensure it matches the version (IPv4 or IPv6)
        // and can't be changed if IPs are attached to servers
        $rules['base_ip'] = [
            'required',
            function (string $attribute, mixed $value, \Closure $fail) use ($addressBlock): void {
                $version = $addressBlock->version;

                if ($version === AddressVersion::IPv4 && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $fail(__('The base IP must be a valid IPv4 address when version is IPv4.'));
                } elseif ($version === AddressVersion::IPv6 && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $fail(__('The base IP must be a valid IPv6 address when version is IPv6.'));
                } elseif (! filter_var($value, FILTER_VALIDATE_IP)) {
                    $fail(__('The base IP must be a valid IP address.'));
                }
            },
            $criticalFieldValidation,
        ];

        // Add validation for prefix_length_from and prefix_length_to
        $rules['prefix_length_from'][] = $criticalFieldValidation;
        $rules['prefix_length_to'][] = $criticalFieldValidation;

        $rules['gateway'] = [
            'nullable',
            function (string $attribute, mixed $value, \Closure $fail) use ($addressBlock): void {
                if (empty($value)) {
                    return;
                }

                $version = $addressBlock->version;

                if ($version === AddressVersion::IPv4 && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $fail(__('The gateway must be a valid IPv4 address when version is IPv4.'));
                } elseif ($version === AddressVersion::IPv6 && ! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $fail(__('The gateway must be a valid IPv6 address when version is IPv6.'));
                } elseif (! filter_var($value, FILTER_VALIDATE_IP)) {
                    $fail(__('The gateway must be a valid IP address.'));
                }
            },
        ];

        return $rules;
    }
}
