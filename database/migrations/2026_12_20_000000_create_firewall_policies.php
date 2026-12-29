<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firewall rules an admin puts on every server on the panel, or on the nodes
 * carrying every one of a set of tags.
 *
 * The rules live in a Proxmox security group, one per policy in each cluster
 * the policy reaches, and each server it covers gets a `GROUP` rule at the top
 * of its own ruleset. The rules are kept here too, so a cluster that never had
 * the group can be given it, and a group changed by hand can be put back.
 *
 * `firewall_policy_server` holds the exceptions, keyed by (policy, server): an
 * admin exempting a server, or its client turning the policy off where the
 * admin allowed that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('firewall_policies', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            $table->string('name', 40);
            $table->boolean('applies_to_all_nodes')->default(true);
            // Ignored when the policy applies to all nodes.
            $table->jsonb('node_tags')->default('[]');
            // An ordered list of rules, in the shape the admin API takes them.
            $table->jsonb('rules')->default('[]');
            $table->boolean('clients_can_disable')->default(false);
            $table->string('client_note', 255)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('firewall_policy_server', function (Blueprint $table): void {
            $table->foreignId('firewall_policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_exempt')->default(false);
            $table->boolean('is_turned_off')->default(false);
            $table->timestamps();

            $table->primary(['firewall_policy_id', 'server_id']);
            $table->index('server_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('firewall_policy_server');
        Schema::dropIfExists('firewall_policies');
    }
};
