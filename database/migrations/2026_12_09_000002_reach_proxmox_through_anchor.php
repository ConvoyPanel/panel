<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The panel reaches each node's Proxmox API through the node's agent, which
 * holds its own API token. The panel no longer keeps a token or a Proxmox port
 * for a node.
 *
 * `address_candidates` holds the addresses a newly enrolled node might be
 * reached at, until the first one that works is found. Enrollment cannot find
 * it, because the agent only starts serving after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['token_id', 'token_secret', 'port']);
            $table->json('address_candidates')->nullable()->after('fqdn');
        });
    }

    public function down(): void
    {
        // The tokens are gone; the columns come back empty.
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('address_candidates');
            $table->integer('port')->default(8006);
            $table->string('token_id')->default('');
            $table->text('token_secret')->default('');
        });
    }
};
