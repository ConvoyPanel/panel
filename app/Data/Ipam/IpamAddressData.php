<?php

namespace App\Data\Ipam;

use App\Data\Server\ServerData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Network\AddressVersion;
use App\Models\Address;
use Spatie\LaravelData\Attributes\LoadRelation;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Optional;

#[MapInputName(SnakeCaseMapper::class)]
class IpamAddressData extends Data
{
    public function __construct(
        public int $id,
        public int $addressBlockId,
        public ?int $serverId,
        public AddressState $state,
        public ?AddressStateReason $stateReason,
        /** Why an operator reserved it. Only a reserved address has one. */
        public ?string $note,
        public AddressVersion $version,
        public string $ip,
        public int $prefixLength,
        public ?string $gateway,
        public ?string $macAddress,
        #[LoadRelation]
        public Lazy|ServerData|null $server,
        #[LoadRelation]
        public Lazy|AddressBlockData $addressBlock,
        /**
         * Only on a server's own list. Cloud-init sets up the primary address of
         * each version; the others are set up in the guest.
         */
        public Optional|bool $isPrimary = new Optional,
    ) {}

    public static function fromModel(Address $address): self
    {
        return new self(
            id: $address->id,
            addressBlockId: $address->address_block_id,
            serverId: $address->server_id,
            state: $address->state,
            stateReason: $address->state_reason,
            note: $address->note,
            version: $address->version,
            ip: $address->ip,
            prefixLength: $address->prefix_length,
            gateway: $address->gateway,
            macAddress: $address->mac_address,
            server: Lazy::whenLoaded(
                'server',
                $address,
                fn () => $address->server
                    ? ServerData::from($address->server)
                    : null,
            ),
            addressBlock: Lazy::whenLoaded(
                'addressBlock',
                $address,
                fn () => AddressBlockData::from($address->addressBlock),
            ),
        );
    }
}
