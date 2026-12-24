<?php

namespace App\Data\User;

use App\Models\Passkey;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class PasskeyData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        public ?CarbonImmutable $lastUsedAt,
        public CarbonImmutable $createdAt,
        // The address it was made at, if the panel has moved since: it works only there.
        public ?string $formerAddress = null,
    ) {}

    public static function fromModel(Passkey $passkey): self
    {
        return new self(
            id: $passkey->id,
            name: $passkey->name,
            lastUsedAt: $passkey->last_used_at
                ? CarbonImmutable::parse($passkey->last_used_at)
                : null,
            createdAt: CarbonImmutable::parse($passkey->created_at),
            formerAddress: $passkey->formerAddress(),
        );
    }
}
