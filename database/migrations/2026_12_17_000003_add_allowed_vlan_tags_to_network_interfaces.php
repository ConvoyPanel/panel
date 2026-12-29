<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The tags a VLAN-aware bridge lets through, as Proxmox reports them in
     * `bridge_vids`. Null means Proxmox's default, 2–4094.
     */
    public function up(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->text('allowed_vlan_tags')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->dropColumn('allowed_vlan_tags');
        });
    }
};
