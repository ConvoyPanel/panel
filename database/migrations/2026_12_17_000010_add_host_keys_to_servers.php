<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The public halves of a guest's SSH host keys as its agent last reported them, so the
 * server's Security page can show them while the guest is off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->json('host_keys')->nullable();
            $table->timestamp('host_keys_fetched_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['host_keys', 'host_keys_fetched_at']);
        });
    }
};
