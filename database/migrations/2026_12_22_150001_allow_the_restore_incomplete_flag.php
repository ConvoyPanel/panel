<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `restore_incomplete`: a backup was restored, but the server's own plan, network and firewall
 * couldn't be written back.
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
    ];

    public function up(): void
    {
        EnumCheck::sync('servers', 'flag_reason', [...self::BEFORE, 'restore_incomplete']);
    }

    public function down(): void
    {
        DB::table('servers')
            ->where('flag_reason', 'restore_incomplete')
            ->update(['flagged_at' => null, 'flag_reason' => null, 'flag_properties' => null]);

        EnumCheck::sync('servers', 'flag_reason', self::BEFORE);
    }
};
