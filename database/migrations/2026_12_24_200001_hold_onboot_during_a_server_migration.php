<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a migration switched the source guest's "Start at boot" off, and
     * has to switch it on again for the copy or, undone, for the guest itself.
     */
    public function up(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            $table->boolean('holds_onboot')->default(false)->after('was_running');
        });
    }

    public function down(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            $table->dropColumn('holds_onboot');
        });
    }
};
