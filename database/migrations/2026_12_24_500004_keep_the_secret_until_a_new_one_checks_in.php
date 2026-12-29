<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Enrolling again used to replace the secret at once, so an enrollment that
 * failed halfway locked out the Anchor that was running. The new secret waits
 * here until something calls the panel with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->text('agent_pending_secret')->nullable();
        });

        Schema::table('relays', function (Blueprint $table): void {
            $table->text('pending_secret')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('agent_pending_secret');
        });

        Schema::table('relays', function (Blueprint $table): void {
            $table->dropColumn('pending_secret');
        });
    }
};
