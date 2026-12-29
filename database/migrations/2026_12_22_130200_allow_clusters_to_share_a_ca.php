<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A node separated from a cluster without a reinstall keeps the cluster's
     * CA, and a cluster founded on that node has it too. Both are recorded, and
     * told apart by their members.
     */
    public function up(): void
    {
        Schema::table('clusters', function (Blueprint $table): void {
            $table->dropUnique(['fingerprint']);
            $table->index('fingerprint');
        });
    }

    public function down(): void
    {
        Schema::table('clusters', function (Blueprint $table): void {
            $table->dropIndex(['fingerprint']);
            $table->unique('fingerprint');
        });
    }
};
