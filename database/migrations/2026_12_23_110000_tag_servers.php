<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tags on servers, and policies that cover the servers carrying every one of
 * a set of them.
 *
 * `proxmox_tags` are the tags Convoy put on the guest in Proxmox, so it can
 * take its own off again and leave the ones somebody else added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->jsonb('tags')->default('[]');
            $table->jsonb('proxmox_tags')->default('[]');
        });

        foreach (['firewall_policies', 'backup_policies'] as $policies) {
            Schema::table($policies, function (Blueprint $table): void {
                // Ignored when the policy applies to all nodes, and never filled together with `node_tags`.
                $table->jsonb('server_tags')->default('[]');
            });
        }
    }

    public function down(): void
    {
        foreach (['firewall_policies', 'backup_policies'] as $policies) {
            Schema::table($policies, function (Blueprint $table): void {
                $table->dropColumn('server_tags');
            });
        }

        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['tags', 'proxmox_tags']);
        });
    }
};
