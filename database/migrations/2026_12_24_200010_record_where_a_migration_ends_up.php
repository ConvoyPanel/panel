<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            // Null for a migration that an older version of the panel started.
            $table->string('disposition')->nullable()->after('destination_storage');
            $table->foreignId('destination_interface_id')->nullable()->after('disposition')
                ->constrained('network_interfaces')->nullOnDelete();
        });

        EnumCheck::sync('server_migration_transfers', 'disposition', ['preserve', 'reallocate', 'blocked']);
    }

    public function down(): void
    {
        Schema::table('server_migration_transfers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('destination_interface_id');
            $table->dropColumn('disposition');
        });
    }
};
