<?php

namespace App\Models\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Finds addresses by what somebody has of one: all of it, its start, or a network it's in. */
final class AddressSearch
{
    /** Part of an address too: `10.30.10` is what somebody has typed on the way to one. */
    public static function isFor(string $term): bool
    {
        return preg_match('/^[0-9a-f]*[.:][0-9a-f.:]*(?:\/\d{1,3})?$/i', $term) === 1;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  Of addresses, also as a relation's.
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, string $term): Builder
    {
        [$ip, $length] = array_pad(explode('/', $term, 2), 2, null);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            // `ip` is an inet column and has no LIKE; `host()` is the bare address as text.
            return $query->whereRaw('host(addresses.ip) like ?', [strtolower($term).'%']);
        }

        if ($length !== null) {
            return (int) $length <= (str_contains($ip, ':') ? 128 : 32)
                ? $query->whereRaw('addresses.ip <<= network(?::inet)', ["{$ip}/{$length}"])
                : $query->whereRaw('false');
        }

        // An address in a subnet a server has is the server's: abuse reports name one, not the /64.
        return $query->whereRaw(
            'set_masklen(addresses.ip, (select prefix_length_to from address_blocks where address_blocks.id = addresses.address_block_id)) >>= ?::inet',
            [$ip],
        );
    }
}
