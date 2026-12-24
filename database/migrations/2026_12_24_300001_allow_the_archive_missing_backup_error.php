<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `archive_missing`: Proxmox reported a finished backup, but its storage has no archive of it.
 */
return new class extends Migration
{
    private const BEFORE = ['storage_exceeded', 'timeout', 'limit_reached', 'other'];

    public function up(): void
    {
        EnumCheck::sync('backups', 'error_code', [...self::BEFORE, 'archive_missing']);
    }

    public function down(): void
    {
        DB::table('backups')->where('error_code', 'archive_missing')->update(['error_code' => 'other']);

        EnumCheck::sync('backups', 'error_code', self::BEFORE);
    }
};
