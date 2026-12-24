<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `certificate_expired`, `clock_skew` and `no_ipv6` were "couldn't verify the
 * certificate", "Anchor can't carry the calls" and "the node refused the
 * connection", whose advice doesn't help with any of them.
 */
return new class extends Migration
{
    private const BEFORE = ['tls_error', 'connection_refused', 'timeout', 'dns_error', 'token_invalid', 'token_missing_permissions', 'agent_unavailable', 'proxmox_unreachable', 'other', 'anchor_token_rejected'];

    public function up(): void
    {
        EnumCheck::sync('nodes', 'status_code', [...self::BEFORE, 'certificate_expired', 'clock_skew', 'no_ipv6']);
    }

    public function down(): void
    {
        // The poll writes the code again within a minute; until then the nearest older one.
        foreach (['certificate_expired' => 'tls_error', 'clock_skew' => 'agent_unavailable', 'no_ipv6' => 'connection_refused'] as $code => $older) {
            DB::table('nodes')->where('status_code', $code)->update(['status_code' => $older]);
        }

        EnumCheck::sync('nodes', 'status_code', self::BEFORE);
    }
};
