<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the node's part of its cluster has quorum, as of the last poll. On
 * the node rather than the cluster: when a cluster splits, the members on one
 * side can have it while the ones on the other don't. Null for a node outside
 * a cluster.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->boolean('has_quorum')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('has_quorum');
        });
    }
};
