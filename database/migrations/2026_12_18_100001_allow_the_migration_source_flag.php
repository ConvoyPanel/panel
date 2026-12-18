<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `migration_source_unconfirmed`: a migration moved the server but couldn't
 * confirm the source node deleted its old copy.
 */
return new class extends Migration
{
    private const BEFORE = ['duplicate_vmid', 'unregistered_node', 'identity_mismatch', 'missing_bridge', 'unreachable_addresses'];

    public function up(): void
    {
        EnumCheck::sync('servers', 'flag_reason', [...self::BEFORE, 'migration_source_unconfirmed']);
    }

    public function down(): void
    {
        DB::table('servers')
            ->where('flag_reason', 'migration_source_unconfirmed')
            ->update(['flagged_at' => null, 'flag_reason' => null, 'flag_properties' => null]);

        EnumCheck::sync('servers', 'flag_reason', self::BEFORE);
    }
};
