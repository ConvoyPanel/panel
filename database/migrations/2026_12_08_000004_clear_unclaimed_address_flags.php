<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adoption flagged a server whose addresses it couldn't all claim. The import
 * wizard never leaves an address unclaimed, so the reason is gone; clear the
 * flags it left before the enum case goes, or those rows fail to load.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('servers')
            ->where('flag_reason', 'unclaimed_addresses')
            ->update(['flagged_at' => null, 'flag_reason' => null, 'flag_properties' => null]);
    }

    public function down(): void
    {
        // The flags were advisory and nothing reads them any more.
    }
};
