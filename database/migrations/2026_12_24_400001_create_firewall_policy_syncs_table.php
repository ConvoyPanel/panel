<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The nodes that don't have the latest version of a firewall policy yet. A row
 * goes when the node is brought up to date. `failed_at` is null while the first
 * try is still to come, and `error` is null when the node didn't answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('firewall_policy_syncs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('firewall_policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->string('error', 255)->nullable();
            $table->timestamp('failed_at')->nullable();

            $table->unique(['firewall_policy_id', 'node_id']);
            $table->index('node_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('firewall_policy_syncs');
    }
};
