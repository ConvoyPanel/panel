<?php

namespace App\Data\Server;

use App\Enums\Admin\AdminPermission;
use App\Models\User;
use App\Support\Viewer;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * The account a server belongs to, as the admin server list names it: a name and a picture
 * beside it. Nothing about the account's role or other servers, which the list does not show.
 */
class ServerOwnerData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        /** Only for a role that reads accounts. */
        public Optional|string $email,
        public ?string $avatarUrl,
    ) {}

    public static function fromModel(User $user): self
    {
        return new self(
            id: $user->id,
            name: $user->name,
            email: Viewer::isStaffWithout(AdminPermission::USERS_READ) ? new Optional : $user->email,
            avatarUrl: $user->avatarUrl(),
        );
    }
}
