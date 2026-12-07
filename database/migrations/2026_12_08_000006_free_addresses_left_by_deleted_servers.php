<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a server nulled its addresses' `server_id` but left them "assigned", and the
 * allocator only takes "available" rows, so every address of a deleted server was lost to
 * the pool. Server deletion now frees them; this frees the ones already stuck.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('addresses')
            ->whereNull('server_id')
            ->where('state', 'assigned')
            ->update(['state' => 'available', 'state_reason' => null]);
    }

    public function down(): void
    {
        // Nothing to restore: which server they belonged to is gone.
    }
};
