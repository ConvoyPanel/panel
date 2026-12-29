<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            $table->timestamp('export_lost_at')->nullable()->after('install_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            $table->dropColumn('export_lost_at');
        });
    }
};
