<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The SMBIOS UUID of the VM a backup is of, and the ones a server's VM had before its current one.
 * A backup is only restored when the two go together.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->jsonb('former_smbios_uuids')->nullable()->after('smbios_uuid');
        });

        Schema::table('backups', function (Blueprint $table): void {
            $table->uuid('guest_uuid')->nullable()->after('node_id');
        });
    }

    public function down(): void
    {
        Schema::table('backups', fn (Blueprint $table) => $table->dropColumn('guest_uuid'));
        Schema::table('servers', fn (Blueprint $table) => $table->dropColumn('former_smbios_uuids'));
    }
};
