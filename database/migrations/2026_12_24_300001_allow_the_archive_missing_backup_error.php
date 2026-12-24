<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `archive_missing`: Proxmox reported a finished backup, but its storage has no archive of it.
 * `namespace_shared`: another node uses the same VMID in the namespace of a backup server.
 */
return new class extends Migration
{
    private const BEFORE = ['storage_exceeded', 'timeout', 'limit_reached', 'other'];

    private const ADDED = ['archive_missing', 'namespace_shared'];

    public function up(): void
    {
        EnumCheck::sync('backups', 'error_code', [...self::BEFORE, ...self::ADDED]);
    }

    public function down(): void
    {
        DB::table('backups')->whereIn('error_code', self::ADDED)->update(['error_code' => 'other']);

        EnumCheck::sync('backups', 'error_code', self::BEFORE);
    }
};
