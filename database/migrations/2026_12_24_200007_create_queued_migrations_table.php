<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Servers that are to move one after another. A row is one server's turn: it
 * gets the deployment once its move has started, and goes when that is over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queued_migrations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('batch')->index();
            $table->foreignId('server_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storage_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('network_interface_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('acknowledges_address_change')->default(false);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deployment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queued_migrations');
    }
};
