<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A local storage is one definition in a cluster and a different disk on
     * every node, so a node can have its own limits for it. Without
     * `has_own_settings` the storage's own apply.
     */
    public function up(): void
    {
        Schema::table('storage_to_node', function (Blueprint $table): void {
            $table->boolean('has_own_settings')->default(false);
            $table->unsignedBigInteger('reserved_bytes')->nullable();
            $table->unsignedInteger('overallocate')->nullable();
            $table->boolean('is_placement_target')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('storage_to_node', function (Blueprint $table): void {
            $table->dropColumn(['has_own_settings', 'reserved_bytes', 'overallocate', 'is_placement_target']);
        });
    }
};
