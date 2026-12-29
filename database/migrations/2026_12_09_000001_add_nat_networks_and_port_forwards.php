<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            // The Proxmox SDN zone (and vnet, same name) Convoy created for this
            // interface. Null for a bridge that was already on the node.
            $table->string('sdn_zone', 8)->nullable()->after('vlan_tag');
            // Public ports customers may forward to servers on this bridge.
            // Both null means port forwarding is off.
            $table->unsignedInteger('port_forward_start')->nullable()->after('sdn_zone');
            $table->unsignedInteger('port_forward_end')->nullable()->after('port_forward_start');
            // Per server; null means no cap beyond the range itself.
            $table->unsignedSmallInteger('port_forward_limit')->nullable()->after('port_forward_end');
            // The address shown to customers for their forwards.
            $table->string('public_address')->nullable()->after('port_forward_limit');
        });

        Schema::create('port_forwards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('protocol', 8);
            $table->unsignedInteger('public_port');
            $table->unsignedInteger('private_port');
            $table->string('description', 191)->nullable();
            $table->timestamps();

            $table->index(['public_port', 'protocol']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('port_forwards');

        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->dropColumn([
                'sdn_zone',
                'port_forward_start',
                'port_forward_end',
                'port_forward_limit',
                'public_address',
            ]);
        });
    }
};
