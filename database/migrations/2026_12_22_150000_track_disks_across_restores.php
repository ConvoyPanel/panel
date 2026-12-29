<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When a disk was added, which tells a restore whether it is newer than the backup: Proxmox
 * reuses volume names, so the disk in a slot and the one in the backup can share theirs. Null
 * for a disk from before this column.
 *
 * And what a deployment has to remember between its jobs, such as the firewall rules a restore
 * overwrites.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_disks', function (Blueprint $table): void {
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->json('context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('server_disks', function (Blueprint $table): void {
            $table->dropColumn('created_at');
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('context');
        });
    }
};
