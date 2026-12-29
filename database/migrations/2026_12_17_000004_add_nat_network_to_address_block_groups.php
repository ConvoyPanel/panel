<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The NAT network a pool was made for. Its block is the network's subnet
     * in Proxmox, so the pool can't be attached elsewhere, detached, or have
     * its blocks changed. Null for every other pool.
     *
     * Existing pools aren't filled in: creating a NAT network failed on every
     * real node until this release, so there are none to find.
     */
    public function up(): void
    {
        Schema::table('address_block_groups', function (Blueprint $table): void {
            $table->foreignId('nat_network_id')
                ->nullable()
                ->unique()
                ->constrained('network_interfaces')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('address_block_groups', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('nat_network_id');
        });
    }
};
