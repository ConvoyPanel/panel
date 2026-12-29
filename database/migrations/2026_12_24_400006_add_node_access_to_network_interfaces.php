<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** How the servers on a bridge reach the node, and what has to happen before they are kept off it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->boolean('is_node_block_waiting')->default(false);
            $table->jsonb('node_block_waits')->nullable();
            $table->jsonb('node_access_allowed')->nullable();
            $table->jsonb('node_interfaces')->nullable();
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->jsonb('network_addresses')->nullable();
            $table->jsonb('agent_tailnet_exposed')->nullable();
        });

        // The networks Convoy made are blocked by default. Their servers may still use the node
        // for DNS, so this waits until `ReconcileNodeAccessJob` has looked.
        DB::table('network_interfaces')->whereNotNull('sdn_zone')->update(['is_node_block_waiting' => true]);
    }

    public function down(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->dropColumn(['is_node_block_waiting', 'node_block_waits', 'node_access_allowed', 'node_interfaces']);
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['network_addresses', 'agent_tailnet_exposed']);
        });
    }
};
