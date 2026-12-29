<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `flag_reason` on `servers` and `clusters` held an English sentence. It now
 * holds a key (ServerFlagReason, ClusterFlagReason) and the values the
 * sentence used to interpolate move to `flag_properties`, so the frontend can
 * word it, and later translate it, without touching stored rows.
 *
 * Standing flags are cleared rather than parsed back out of their sentences.
 * Flags have not shipped in a release, and the poll raises every placement
 * flag that still applies again within a minute.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['servers', 'clusters'] as $table) {
            DB::table($table)
                ->whereNotNull('flagged_at')
                ->orWhereNotNull('flag_reason')
                ->update(['flagged_at' => null, 'flag_reason' => null]);

            Schema::table($table, function (Blueprint $table): void {
                $table->json('flag_properties')->nullable()->after('flag_reason');
            });
        }
    }

    public function down(): void
    {
        foreach (['servers', 'clusters'] as $table) {
            DB::table($table)
                ->whereNotNull('flagged_at')
                ->update(['flagged_at' => null, 'flag_reason' => null]);

            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('flag_properties');
            });
        }
    }
};
