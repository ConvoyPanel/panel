<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The kernel and QEMU a node runs, the kernel it only uses after a
     * restart, whether it has a repository to get updates from, and when all
     * of it was read.
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('pve_kernel_version')->nullable();
            $table->string('pve_kernel_pending_version')->nullable();
            $table->string('pve_qemu_version')->nullable();
            $table->boolean('pve_has_repository')->nullable();
            $table->timestamp('pve_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn([
                'pve_kernel_version',
                'pve_kernel_pending_version',
                'pve_qemu_version',
                'pve_has_repository',
                'pve_checked_at',
            ]);
        });
    }
};
