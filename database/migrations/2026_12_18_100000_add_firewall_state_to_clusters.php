<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Whether Proxmox enforces guest firewalls in this scope. The datacenter
 * firewall is off on a fresh Proxmox install, and while it is off no server
 * firewall rule, policy or address filter does anything. Null until the first
 * check. `firewall_enabling_at` is set while an admin's request to turn it on
 * runs, and `firewall_error` holds why the last such request failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clusters', function (Blueprint $table): void {
            $table->boolean('firewall_enforced')->nullable();
            $table->timestamp('firewall_checked_at')->nullable();
            $table->timestamp('firewall_enabling_at')->nullable();
            $table->string('firewall_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clusters', function (Blueprint $table): void {
            $table->dropColumn(['firewall_enforced', 'firewall_checked_at', 'firewall_enabling_at', 'firewall_error']);
        });
    }
};
