<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `anchor_token_rejected`: Proxmox answered a call Anchor forwarded with a 401,
 * as it does after the node joins a cluster.
 */
return new class extends Migration
{
    private const BEFORE = ['tls_error', 'connection_refused', 'timeout', 'dns_error', 'token_invalid', 'token_missing_permissions', 'agent_unavailable', 'proxmox_unreachable', 'other'];

    public function up(): void
    {
        EnumCheck::sync('nodes', 'status_code', [...self::BEFORE, 'anchor_token_rejected']);
    }

    public function down(): void
    {
        // The poll writes the code again within a minute; until then the nearest older one.
        DB::table('nodes')
            ->where('status_code', 'anchor_token_rejected')
            ->update(['status_code' => 'token_invalid']);

        EnumCheck::sync('nodes', 'status_code', self::BEFORE);
    }
};
