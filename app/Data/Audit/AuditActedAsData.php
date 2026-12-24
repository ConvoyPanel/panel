<?php

namespace App\Data\Audit;

use App\Models\AuditLog;
use App\Services\Auth\StaffSession;
use Spatie\LaravelData\Data;

/**
 * The account somebody of the staff was in when they acted. See {@see StaffSession}.
 */
class AuditActedAsData extends Data
{
    public function __construct(
        public int $id,
        public string $label,
    ) {}

    public static function fromLog(AuditLog $log): ?self
    {
        return $log->acted_as_id === null ? null : new self($log->acted_as_id, $log->acted_as_label ?? __('Unknown'));
    }
}
