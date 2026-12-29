<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When the panel first asked the source node to delete its copy of the guest.
 * Written before the request goes out, so it also covers a request that timed
 * out and may have arrived. From then on a migration only goes forward: the
 * source copy may be gone, so the verified copy on the destination is never
 * removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            $table->timestamp('source_destroy_requested_at')->nullable()->after('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            $table->dropColumn('source_destroy_requested_at');
        });
    }
};
