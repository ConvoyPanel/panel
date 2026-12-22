<?php

namespace App\Services\Users;

use App\Enums\Api\ApiKeyType;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;

class UserDeletionService
{
    public function __construct(
        private SessionRevocationService $sessionRevocation,
        private AvatarService $avatars,
    ) {}

    public function delete(User $user): void
    {
        $this->sessionRevocation->revokeAllForUser($user);
        $user->tokens()->delete();

        // Application tokens outlive the admin who made them, unless they were already refused on
        // that admin's account: with the creator gone from the row, they would work again.
        if (! $user->mayManageTokens()) {
            PersonalAccessToken::query()
                ->where('type', ApiKeyType::APPLICATION)
                ->where('created_by', $user->id)
                ->delete();
        }

        $this->avatars->purge($user);
        $user->delete();
    }
}
