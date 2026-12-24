<?php

namespace App\Data\User;

use App\Models\SessionRecord;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class SessionRecordData extends Data
{
    public function __construct(
        public int $id,
        public ?string $ipAddress,
        public ?string $userAgent,
        public CarbonImmutable $lastActiveAt,
        // Whether this row is the session making the request (can't be silently revoked out from
        // under the user, and gets a "This device" marker in the UI).
        public bool $isCurrent,
        /** Staff who signed in as the account. */
        public bool $isStaff,
    ) {}

    /** @param  bool  $forAdmin  The account's owner isn't told where staff are. */
    public static function fromModel(SessionRecord $record, string $currentSessionId, bool $forAdmin = false): self
    {
        $isStaff = $record->staff_id !== null;
        $isMasked = $isStaff && ! $forAdmin;

        return new self(
            id: $record->id,
            ipAddress: $isMasked ? null : $record->ip_address,
            userAgent: $isMasked ? null : $record->user_agent,
            lastActiveAt: CarbonImmutable::parse($record->last_active_at),
            isCurrent: $record->session_id === $currentSessionId,
            isStaff: $isStaff,
        );
    }
}
