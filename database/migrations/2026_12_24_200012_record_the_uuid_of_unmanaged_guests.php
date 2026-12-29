<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** So that a server whose VM is gone from its node can be told where the VM is now. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unmanaged_guests', function (Blueprint $table): void {
            $table->uuid('smbios_uuid')->nullable()->after('name')->index();
        });

        // The next poll reads their settings again.
        DB::table('unmanaged_guests')->update(['scanned_at' => null]);
    }

    public function down(): void
    {
        Schema::table('unmanaged_guests', fn (Blueprint $table) => $table->dropColumn('smbios_uuid'));
    }
};
