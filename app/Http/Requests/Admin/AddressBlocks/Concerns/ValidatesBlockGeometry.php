<?php

namespace App\Http\Requests\Admin\AddressBlocks\Concerns;

use App\Enums\Network\AddressVersion;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Services\Addresses\BlockOverlapService;
use App\Support\IpAddress;
use Illuminate\Contracts\Validation\Validator;

/**
 * Cross-field checks on a block's geometry. The per-field rules can only bound each prefix to
 * 0..128 in isolation, which is not enough to tell a usable block from one that generates nothing
 * — or one that reaches a negative bit shift in GenerateAddressesAction and 500s.
 */
trait ValidatesBlockGeometry
{
    /**
     * Writes the addresses the way the database hands them back, so an IPv6 typed out in full
     * compares equal to the same address stored short, and the base as its network's first
     * address: 203.0.113.7/24 is 203.0.113.0/24.
     */
    protected function normalizeBlockAddresses(): void
    {
        if ($this->has('base_ip')) {
            $prefix = $this->input('prefix_length_from');

            $this->merge(['base_ip' => IpAddress::network($this->input('base_ip'), is_numeric($prefix) ? (int) $prefix : null)]);
        }

        $this->merge(['gateway' => IpAddress::normalize($this->input('gateway'))]);
    }

    /** Refuses a range that another block in the pool, or on one of its nodes, already covers. */
    protected function validateNoOverlap(Validator $validator, AddressBlockGroup $pool, ?AddressBlock $block = null): void
    {
        $validator->after(function (Validator $validator) use ($pool, $block): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $refusal = app(BlockOverlapService::class)->refusal(
                $this->string('base_ip')->toString(),
                $this->integer('prefix_length_from'),
                $pool,
                $block,
            );

            if ($refusal !== null) {
                $validator->errors()->add('base_ip', $refusal);
            }
        });
    }

    protected function validateBlockGeometry(Validator $validator, AddressVersion $version): void
    {
        $validator->after(function (Validator $validator) use ($version): void {
            // The per-field rules run first; without numeric prefixes there is nothing to compare.
            if ($validator->errors()->hasAny(['prefix_length_from', 'prefix_length_to'])) {
                return;
            }

            $from = $this->integer('prefix_length_from');
            $to = $this->integer('prefix_length_to');
            $max = $version === AddressVersion::IPv4 ? 32 : 128;

            foreach (['prefix_length_from' => $from, 'prefix_length_to' => $to] as $attribute => $value) {
                if ($value > $max) {
                    $validator->errors()->add(
                        $attribute,
                        __('The :attribute may not be greater than :max for an :version block.', ['attribute' => str_replace('_', ' ', $attribute), 'max' => $max, 'version' => $version->value]),
                    );
                }
            }

            if ($validator->errors()->hasAny(['prefix_length_from', 'prefix_length_to'])) {
                return;
            }

            if ($to < $from) {
                $validator->errors()->add(
                    'prefix_length_to',
                    __('The output prefix length must be at least the source prefix length — a block cannot hand out units larger than itself.'),
                );

                return;
            }

            $this->validateGatewayLeavesCapacity($validator, $from, $to);
        });
    }

    /**
     * A block whose gateway sits inside its only allocatable unit has no capacity at all: that unit
     * is auto-reserved, so generation produces one locked row and nothing else. Surface it here
     * rather than letting an operator discover it after hitting Generate.
     */
    private function validateGatewayLeavesCapacity(Validator $validator, int $from, int $to): void
    {
        /** @var ?string $gateway */
        $gateway = $this->input('gateway');

        // Both addresses have to be parseable before the containment check means anything.
        if (empty($gateway) || $from !== $to || $validator->errors()->hasAny(['base_ip', 'gateway'])) {
            return;
        }

        // No version to set — the block reads it back off base_ip.
        $block = new AddressBlock([
            'base_ip' => $this->string('base_ip')->toString(),
            'gateway' => $gateway,
            'prefix_length_from' => $from,
            'prefix_length_to' => $to,
        ]);

        if ($block->containsAddress($gateway)) {
            $validator->errors()->add(
                'gateway',
                __("The gateway falls inside the block's only allocatable unit, which leaves nothing to allocate. Widen the output prefix length or move the gateway outside this block."),
            );
        }
    }
}
