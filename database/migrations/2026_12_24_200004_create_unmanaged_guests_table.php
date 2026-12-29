<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The VMs on each node that the panel has no server for, with the addresses in
 * their Proxmox settings, which no server may be given.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unmanaged_guests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('vmid');
            $table->string('name')->nullable();
            $table->jsonb('addresses')->default('[]');
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();

            $table->unique(['node_id', 'vmid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unmanaged_guests');
    }
};
