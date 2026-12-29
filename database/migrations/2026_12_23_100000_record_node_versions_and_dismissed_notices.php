<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each node's Proxmox VE version and the updates its own repositories
     * offer, and the update notices each user has dismissed: the version each
     * kind of notice was dismissed for, so a newer one shows it again.
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('pve_version')->nullable();
            $table->string('pve_update_version')->nullable();
            $table->string('pve_kernel_update_version')->nullable();
            $table->string('pve_qemu_update_version')->nullable();
            $table->unsignedInteger('pve_updates_count')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->jsonb('dismissed_update_notices')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn([
                'pve_version',
                'pve_update_version',
                'pve_kernel_update_version',
                'pve_qemu_update_version',
                'pve_updates_count',
            ]);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('dismissed_update_notices');
        });
    }
};
