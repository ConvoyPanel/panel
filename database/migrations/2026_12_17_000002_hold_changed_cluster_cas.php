<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cluster CA a node's agent reported that the panel couldn't verify, held
 * until an admin approves it. The node keeps its saved CA until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->text('pending_tls_ca')->nullable()->after('tls_ca');
            $table->timestamp('pending_tls_ca_at')->nullable()->after('pending_tls_ca');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['pending_tls_ca', 'pending_tls_ca_at']);
        });
    }
};
