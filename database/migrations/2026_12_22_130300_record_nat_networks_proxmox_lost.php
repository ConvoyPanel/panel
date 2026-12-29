<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Joining a cluster replaces a node's SDN configuration with the cluster's,
     * and the NAT networks Convoy made on it go with it.
     */
    public function up(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->boolean('is_missing')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->dropColumn('is_missing');
        });
    }
};
