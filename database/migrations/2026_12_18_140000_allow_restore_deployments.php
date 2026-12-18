<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `restore`: a backup restored over the server, tracked as a deployment with
 * one step so that a failed restore has somewhere to say why.
 */
return new class extends Migration
{
    private const BEFORE = ['install', 'reinstall', 'import', 'migrate', 'delete'];

    public function up(): void
    {
        EnumCheck::sync('deployments', 'type', [...self::BEFORE, 'restore']);
    }

    public function down(): void
    {
        // Their steps go with them. The servers keep their lifecycle.
        DB::table('deployments')->where('type', 'restore')->delete();

        EnumCheck::sync('deployments', 'type', self::BEFORE);
    }
};
