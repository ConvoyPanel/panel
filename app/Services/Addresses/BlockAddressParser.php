<?php

namespace App\Services\Addresses;

use App\Data\Ipam\AddressMapData;
use App\Enums\Network\AddressVersion;
use App\Models\AddressBlock;
use App\Support\IpAddress;
use Illuminate\Validation\ValidationException;

/**
 * Text naming addresses in a block, as the units they are.
 *
 * Everywhere takes an address (`2001:db8::5`) or a range of them (`2001:db8::10-2001:db8::1f`).
 * The map's search box also takes the short forms someone types when the block is already on
 * screen: `::5` or `5` for the end of an IPv6 address, `.50` or `50` for an IPv4 one.
 */
class BlockAddressParser
{
    /** The most addresses one request can name: as many as the map ever draws. */
    public const MAX_UNITS = AddressMapData::MAX_UNITS;

    /**
     * The units a list of addresses and ranges covers, in the order given, each once.
     *
     * @param  list<string>  $entries
     * @param  string  $field  The request field the errors belong to.
     * @return list<string>
     *
     * @throws ValidationException
     */
    public function units(AddressBlock $block, array $entries, string $field): array
    {
        $units = [];

        foreach ($entries as $entry) {
            $found = $this->parse($block, $entry, $field)
                ?? $this->fail($field, __(":address isn't an address or a range in this block.", ['address' => $entry]));

            foreach ($found as $unit) {
                $units[$unit] = true;
            }

            if (count($units) > self::MAX_UNITS) {
                $this->tooMany($field);
            }
        }

        return array_map(strval(...), array_keys($units));
    }

    /**
     * One address or range, or null when the text isn't one in this block.
     *
     * @return ?list<string>
     *
     * @throws ValidationException When it is a range, but one that can't be used.
     */
    public function parse(AddressBlock $block, string $text, string $field, bool $allowShort = false): ?array
    {
        $ends = preg_split('/\s*[-–]\s*/u', trim($text)) ?: [];

        if (count($ends) > 2) {
            return null;
        }

        $units = array_map(fn (string $end): ?string => $this->unit($block, $end, $allowShort), $ends);

        if ($units === [] || in_array(null, $units, true)) {
            return null;
        }

        return count($units) === 1 ? $units : $this->between($block, $units[0], $units[1], $field);
    }

    /**
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function between(AddressBlock $block, string $first, string $last, string $field): array
    {
        $stride = $block->unitStride();
        $start = IpAddress::toNumber($first);
        $steps = gmp_div_q(gmp_sub(IpAddress::toNumber($last), $start), $stride);

        if (gmp_sign($steps) < 0) {
            $this->fail($field, __('That range ends before it starts.'));
        }

        if (gmp_cmp($steps, self::MAX_UNITS) >= 0) {
            $this->tooMany($field);
        }

        return array_map(
            fn (int $index): string => (string) IpAddress::fromNumber(
                gmp_add($start, gmp_mul($stride, $index)),
                $block->version === AddressVersion::IPv6,
            ),
            range(0, gmp_intval($steps)),
        );
    }

    /** The unit an address falls in, or null when it isn't in this block. */
    private function unit(AddressBlock $block, string $text, bool $allowShort): ?string
    {
        // A copied prefix (`2001:db8:0:5::/64`) names its unit.
        $text = strtolower(trim(preg_replace('#/'.$block->prefix_length_to.'$#', '', $text) ?? ''));

        if (filter_var($text, FILTER_VALIDATE_IP) && $block->containsAddress($text)) {
            return $block->unitContaining($text);
        }

        $ip = $allowShort ? $this->expand($block, $text) : null;

        return $ip !== null && $block->containsAddress($ip) ? $block->unitContaining($ip) : null;
    }

    /** A short form as the address in this block it stands for. */
    private function expand(AddressBlock $block, string $text): ?string
    {
        $first = $block->firstAllocatableAddress();

        if ($block->version === AddressVersion::IPv4) {
            if (! preg_match('/^\.?\d{1,3}(\.\d{1,3}){0,2}$/', $text)) {
                return null;
            }

            // The last octets, over the block's own.
            $octets = explode('.', ltrim($text, '.'));
            $ip = implode('.', [...array_slice(explode('.', $first), 0, 4 - count($octets)), ...$octets]);

            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
        }

        // Bare digits are the unit's own place in the block: `5` is ::5, or the 5 in 2001:db8:0:5::/64.
        $offset = match (true) {
            preg_match('/^[0-9a-f]{1,4}$/', $text) === 1 => gmp_mul(gmp_init($text, 16), $block->unitStride()),
            str_starts_with($text, '::') => IpAddress::toNumber($text),
            default => null,
        };

        return $offset === null
            ? null
            : IpAddress::fromNumber(gmp_add(IpAddress::toNumber($first), $offset), ipv6: true);
    }

    private function tooMany(string $field): never
    {
        $this->fail($field, __('You can select up to :max addresses at a time.', ['max' => number_format(self::MAX_UNITS)]));
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
