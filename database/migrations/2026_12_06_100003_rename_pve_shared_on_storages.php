<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Names the boolean as a predicate. Still nullable: null means discovery has not run yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            $table->renameColumn('pve_shared', 'is_pve_shared');
        });
    }

    public function down(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            $table->renameColumn('is_pve_shared', 'pve_shared');
        });
    }
};
