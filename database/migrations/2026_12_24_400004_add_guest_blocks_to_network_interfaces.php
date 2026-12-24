<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the servers on a bridge are kept off the node's own ports and off its
 * tailnet, and what the node's Anchor last said about it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table) {
            $table->boolean('is_node_blocked')->default(false);
            $table->boolean('is_tailnet_blocked')->default(false);
        });

        Schema::table('nodes', function (Blueprint $table) {
            $table->jsonb('agent_guest_networks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table) {
            $table->dropColumn(['is_node_blocked', 'is_tailnet_blocked']);
        });

        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn('agent_guest_networks');
        });
    }
};
