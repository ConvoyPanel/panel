<?php

namespace App\Models;

use App\Enums\Api\ApiKeyType;
use App\Rules\IpAddressOrCidr;
use App\Services\Users\UserDeletionService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * @property ApiKeyType $type
 * @property ?int $created_by
 * @property ?array<int, string> $allowed_networks
 * @property ?User $createdBy
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'type',
        'name',
        'token',
        'abilities',
        'allowed_networks',
        'expires_at',
        'created_by',
    ];

    /**
     * The admin who minted this token. Kept for audit; nulled (not cascaded) if that user is
     * deleted, so an application token outlives its creator.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Whether this is an application token whose creator lost the right to make one: they are
     * suspended, or their role no longer has `tokens.manage`. It works again once they get it
     * back. A token with no creator on record (made on the command line, or whose creator was
     * deleted while in good standing) isn't blocked; {@see UserDeletionService} deletes the
     * others with their creator.
     */
    public function isCreatorBlocked(): bool
    {
        if ($this->type !== ApiKeyType::APPLICATION || $this->created_by === null) {
            return false;
        }

        $creator = $this->loadMissing('createdBy')->createdBy;

        return $creator !== null && ! $creator->mayManageTokens();
    }

    /** Whether an IP allowlist narrows where the token works. A list with a /0 in it doesn't. */
    public function isNetworkRestricted(): bool
    {
        $networks = $this->allowed_networks ?? [];

        return $networks !== [] && ! Arr::first($networks, IpAddressOrCidr::coversEverything(...));
    }

    protected function casts(): array
    {
        return [
            'type' => ApiKeyType::class,
            'abilities' => 'json',
            'allowed_networks' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
