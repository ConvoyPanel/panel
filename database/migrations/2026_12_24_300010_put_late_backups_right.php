<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A backup that took over six hours was marked as failed and stayed so after it had succeeded. One
 * with the name of its archive on record did succeed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('backups')
            ->where('error_code', 'timeout')
            ->where('error_message', 'Backup did not complete in time and was marked as failed.')
            ->whereNotNull('file_name')
            ->where('size', '>', 0)
            ->update(['error_code' => null, 'error_message' => null]);
    }

    public function down(): void {}
};
