<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The panel hands out VMIDs itself, one cluster (or standalone node) at a time,
 * instead of taking Proxmox's `cluster/nextid`, which reserves nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vmid_scopes', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_type', 16);
            $table->unsignedBigInteger('scope_id');
            $table->unsignedInteger('next_vmid')->nullable();
            $table->unsignedInteger('range_start')->nullable();
            $table->unsignedInteger('range_end')->nullable();
            $table->timestamps();

            $table->unique(['scope_type', 'scope_id']);
        });

        EnumCheck::sync('vmid_scopes', 'scope_type', ['cluster', 'node']);

        // Proxmox's own bounds on a VMID.
        DB::statement(<<<'SQL'
            ALTER TABLE vmid_scopes ADD CONSTRAINT vmid_scopes_range_check CHECK (
                (range_start IS NULL OR range_start BETWEEN 100 AND 999999999)
                AND (range_end IS NULL OR range_end BETWEEN 100 AND 999999999)
                AND (range_start IS NULL OR range_end IS NULL OR range_start <= range_end)
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('vmid_scopes');
    }
};
