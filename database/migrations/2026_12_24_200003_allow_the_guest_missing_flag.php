<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `guest_missing`: the server's node answers, but doesn't have the server's VM.
 */
return new class extends Migration
{
    private const BEFORE = [
        'duplicate_vmid',
        'unregistered_node',
        'identity_mismatch',
        'missing_bridge',
        'unreachable_addresses',
        'migration_source_unconfirmed',
        'restore_incomplete',
    ];

    public function up(): void
    {
        EnumCheck::sync('servers', 'flag_reason', [...self::BEFORE, 'guest_missing']);
    }

    public function down(): void
    {
        DB::table('servers')
            ->where('flag_reason', 'guest_missing')
            ->update(['flagged_at' => null, 'flag_reason' => null, 'flag_properties' => null]);

        EnumCheck::sync('servers', 'flag_reason', self::BEFORE);
    }
};
