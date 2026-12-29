<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the server's tags still have to be copied to its guest in Proxmox: the
 * node was away, or the guest was locked by a backup, for longer than the copy
 * is tried.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->boolean('proxmox_tags_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('proxmox_tags_pending');
        });
    }
};
