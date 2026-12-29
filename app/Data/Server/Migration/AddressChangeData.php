<?php

namespace App\Data\Server\Migration;

use App\Enums\Network\AddressVersion;
use App\Models\Address;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Data;

/** An address of a server that a move replaces. */
class AddressChangeData extends Data
{
    public function __construct(
        public readonly AddressVersion $version,
        public readonly string $from,
        public readonly string $to,
    ) {}

    /**
     * Pairs what a server gives up with what it gets instead, each version in
     * the order given. Both have the same number of each.
     *
     * @param  Collection<int, Address>  $released
     * @param  Collection<int, Address>  $allocated
     * @return list<self>
     */
    public static function pair(Collection $released, Collection $allocated): array
    {
        $new = $allocated->groupBy(fn (Address $address) => $address->version->value);

        return $released
            ->sortBy(fn (Address $address): int => $address->version === AddressVersion::IPv4 ? 0 : 1)
            ->map(function (Address $address) use ($new) {
                $replacement = $new->get($address->version->value)?->shift();

                return $replacement === null ? null : new self($address->version, $address->ip, $replacement->ip);
            })
            ->filter()
            ->values()
            ->all();
    }
}
