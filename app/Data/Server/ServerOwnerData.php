<?php

namespace App\Data\Server;

use App\Models\User;
use Spatie\LaravelData\Data;

/**
 * The account a server belongs to, as the admin server list names it: a name and a picture
 * beside it. Nothing about the account's role or other servers, which the list does not show.
 */
class ServerOwnerData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public ?string $avatarUrl,
    ) {}

    public static function fromModel(User $user): self
    {
        return new self(
            id: $user->id,
            name: $user->name,
            email: $user->email,
            avatarUrl: $user->avatarUrl(),
        );
    }
}
