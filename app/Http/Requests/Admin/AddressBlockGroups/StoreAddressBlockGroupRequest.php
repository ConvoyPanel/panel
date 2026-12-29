<?php

namespace App\Http\Requests\Admin\AddressBlockGroups;

use App\Enums\Network\AddressVersion;
use App\Http\Requests\Admin\AddressBlockGroups\Concerns\ValidatesPoolInterface;
use App\Http\Requests\Admin\AddressBlocks\Concerns\ValidatesBlockGeometry;
use App\Services\Addresses\BlockOverlapService;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Arr;
use IPLib\Factory as IPFactory;

/** A pool, with `cidr` its first block, and with `network_interface_id` the bridge whose servers use it. */
class StoreAddressBlockGroupRequest extends AddressBlockGroupRequest
{
    use ValidatesBlockGeometry, ValidatesPoolInterface;

    protected function prepareForValidation(): void
    {
        $cidr = $this->input('cidr');
        $range = is_string($cidr) && str_contains($cidr, '/') ? IPFactory::parseRangeString(trim($cidr)) : null;

        // Under the names a block has, for the checks it shares with the requests for one.
        $this->merge([
            'base_ip' => $range?->getStartAddress()->toString(),
            'prefix_length_from' => $range?->getNetworkPrefix(),
        ]);

        // One address for each server, unless it says otherwise.
        if ($range !== null && ! $this->filled('prefix_length_to')) {
            $this->merge(['prefix_length_to' => $this->version($this->input('base_ip')) === AddressVersion::IPv6 ? 128 : 32]);
        }

        $this->normalizeBlockAddresses();
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'cidr' => ['nullable', 'required_with:gateway,prefix_length_to', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->input('base_ip') === null) {
                    $fail(__('Enter a network such as 203.0.113.0/24 or 2001:db8::/48.'));
                }
            }],
            'gateway' => ['nullable', 'ip', function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->input('base_ip') !== null && $this->version($value) !== $this->version($this->input('base_ip'))) {
                    $fail(__("The gateway and the network aren't the same IP version."));
                }
            }],
            'prefix_length_to' => 'nullable|integer|min:0|max:128',
            ...$this->poolInterfaceRules(),
            'network_interface_id' => 'nullable|required_with:vlan_tag|integer|exists:network_interfaces,id',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        if ($this->input('base_ip') !== null) {
            $this->validateBlockGeometry($validator, $this->version($this->input('base_ip')));
        }

        $validator->after(function (Validator $validator): void {
            $interface = $this->filled('network_interface_id') ? $this->poolInterface($validator) : null;

            if ($interface === null || $this->block() === null || $validator->errors()->isNotEmpty()) {
                return;
            }

            $refusal = app(BlockOverlapService::class)->newPoolRefusal(
                $this->string('base_ip')->toString(),
                $this->integer('prefix_length_from'),
                $interface,
                $this->poolVlanTag(),
            );

            if ($refusal !== null) {
                $validator->errors()->add('cidr', $refusal);
            }
        });
    }

    /** @return array<string, mixed> */
    public function pool(): array
    {
        return Arr::only($this->validated(), ['name', 'description', 'nameservers']);
    }

    /** @return array{base_ip: string, gateway: ?string, prefix_length_from: int, prefix_length_to: int}|null */
    public function block(): ?array
    {
        return $this->input('base_ip') === null ? null : [
            'base_ip' => $this->string('base_ip')->toString(),
            'gateway' => $this->input('gateway'),
            'prefix_length_from' => $this->integer('prefix_length_from'),
            'prefix_length_to' => $this->integer('prefix_length_to'),
        ];
    }

    private function version(mixed $ip): AddressVersion
    {
        return is_string($ip) && str_contains($ip, ':') ? AddressVersion::IPv6 : AddressVersion::IPv4;
    }
}
