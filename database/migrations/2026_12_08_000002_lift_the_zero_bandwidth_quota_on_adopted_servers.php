<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adoption wrote a bandwidth limit of 0 instead of -1 (unlimited), so every
 * adopted server was over quota from the start and got throttled by the next
 * rate-limit sync. Lifts the quota on servers the audit log says were adopted
 * and that still carry that 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        $adopted = DB::table('audit_logs')
            ->where('event', 'admin.server.adopted')
            ->whereNotNull('subject_id')
            ->select('subject_id');

        DB::table('servers')
            ->whereIn('id', $adopted)
            ->where('bandwidth_limit', 0)
            ->update(['bandwidth_limit' => -1]);
    }

    public function down(): void
    {
        // Nothing to restore: a zero quota was never a choice anyone made.
    }
};
