<?php

namespace App\Data\Server\Import;

use App\Enums\Network\AddressVersion;
use App\Enums\Server\AddressImportVerdict;
use Spatie\LaravelData\Data;

/**
 * One address from the guest's `ipconfig0`, or another one of the server that lost the guest, and
 * what importing it would take.
 */
class ImportAddressData extends Data
{
    public function __construct(
        public readonly string $ip,
        /** As the guest has it. */
        public readonly int $prefixLength,
        public readonly AddressVersion $version,
        /** The guest's own gateway for this family, from `ipconfig0`. */
        public readonly ?string $gateway,
        public readonly AddressImportVerdict $verdict,
        /** The block it falls in. Null for `outside` and `ambiguous`. */
        public readonly ?ImportRefData $block,
        /** That block's pool. For `unreachable`, the pool to attach to the bridge. */
        public readonly ?ImportRefData $pool,
        /** The existing address row, to unreserve or release. */
        public readonly ?int $addressId,
        /** The server holding it. For `claim`, the one that lost the guest: the import takes it over. */
        public readonly ?ImportRefData $holder,
        /**
         * For `ambiguous`: the blocks on the guest's bridge that contain it.
         *
         * @var array<int, ImportRefData>
         */
        public readonly array $candidates,
    ) {}
}
