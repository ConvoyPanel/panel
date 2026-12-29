<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The storage a disk is being moved to while Proxmox copies it. Null when no move is running.
 * storage_id changes only once the copy has finished.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_disks', function (Blueprint $table): void {
            $table->foreignId('moving_to_storage_id')->nullable()->constrained('storages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('server_disks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('moving_to_storage_id');
        });
    }
};
