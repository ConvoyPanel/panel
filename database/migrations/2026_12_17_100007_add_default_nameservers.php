<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Nameservers a new server is built with. The pool its first address comes from wins, then its
 * node. With neither, Proxmox gives the guest the node's own resolvers, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('address_block_groups', function (Blueprint $table): void {
            $table->json('nameservers')->nullable();
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->json('nameservers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('address_block_groups', function (Blueprint $table): void {
            $table->dropColumn('nameservers');
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('nameservers');
        });
    }
};
