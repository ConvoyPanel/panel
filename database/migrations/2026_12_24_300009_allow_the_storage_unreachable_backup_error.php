<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `storage_unreachable`: the node couldn't connect to the storage the backup should go to.
 */
return new class extends Migration
{
    private const BEFORE = ['storage_exceeded', 'timeout', 'limit_reached', 'other', 'archive_missing', 'namespace_shared'];

    private const ADDED = 'storage_unreachable';

    public function up(): void
    {
        EnumCheck::sync('backups', 'error_code', [...self::BEFORE, self::ADDED]);
    }

    public function down(): void
    {
        DB::table('backups')->where('error_code', self::ADDED)->update(['error_code' => 'other']);

        EnumCheck::sync('backups', 'error_code', self::BEFORE);
    }
};
