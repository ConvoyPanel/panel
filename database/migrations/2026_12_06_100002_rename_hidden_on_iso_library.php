<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An ISO hidden from non-admins, named the way image groups and definitions name the same rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iso_library', function (Blueprint $table): void {
            $table->renameColumn('hidden', 'is_admin_only');
        });
    }

    public function down(): void
    {
        Schema::table('iso_library', function (Blueprint $table): void {
            $table->renameColumn('is_admin_only', 'hidden');
        });
    }
};
