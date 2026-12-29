<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Off, automatic placement doesn't put a new server on the bridge. It can still be chosen by
 * hand. For a NAT network or a storage network that has a pool but isn't where new servers go.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->boolean('is_placement_target')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->dropColumn('is_placement_target');
        });
    }
};
