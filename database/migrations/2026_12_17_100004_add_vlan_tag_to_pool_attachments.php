<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The VLAN a pool serves on a VLAN-aware bridge. A server on the bridge gets addresses only from
 * pools attached for its VLAN, or for any VLAN. Null is any VLAN, which is how every existing
 * attachment stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('address_block_group_to_network_interface', function (Blueprint $table): void {
            $table->unsignedSmallInteger('vlan_tag')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('address_block_group_to_network_interface', function (Blueprint $table): void {
            $table->dropColumn('vlan_tag');
        });
    }
};
