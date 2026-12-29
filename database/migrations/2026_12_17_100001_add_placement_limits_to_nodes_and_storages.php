<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Limits on what a node and its storages take on, for nodes being drained and for
 * thin storage, where live free space says nothing about what has been promised.
 *
 * - nodes.is_accepting_servers: off, nothing new is created on or moved to the node.
 * - nodes.cpu_overallocate: how far the vCPUs handed out may exceed the node's
 *   threads, in percent. Null is no limit, as before.
 * - storages.overallocate: how far the disk sizes handed out may exceed the
 *   storage's capacity, in percent. Null is no limit, as before.
 * - storages.is_placement_target: off, the panel doesn't pick the storage on its
 *   own. It can still be chosen by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->boolean('is_accepting_servers')->default(true);
            $table->integer('cpu_overallocate')->nullable();
        });

        Schema::table('storages', function (Blueprint $table): void {
            $table->integer('overallocate')->nullable();
            $table->boolean('is_placement_target')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            $table->dropColumn(['overallocate', 'is_placement_target']);
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['is_accepting_servers', 'cpu_overallocate']);
        });
    }
};
