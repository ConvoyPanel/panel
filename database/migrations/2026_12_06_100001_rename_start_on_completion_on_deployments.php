<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Names the boolean as a predicate, to match `should_create_vm` beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->renameColumn('start_on_completion', 'should_start_on_completion');
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->renameColumn('should_start_on_completion', 'start_on_completion');
        });
    }
};
