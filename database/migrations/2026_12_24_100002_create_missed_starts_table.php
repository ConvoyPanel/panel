<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Servers that ran before their node restarted and that Proxmox didn't start
 * again, and what the poll needs to know to find them: when the node booted,
 * and which of its servers were running when it last answered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('missed_starts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->timestamp('restarted_at');
            $table->string('cause')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
        });

        EnumCheck::sync('missed_starts', 'cause', ['storage_offline', 'start_failed', 'start_on_boot_off', 'unknown']);

        Schema::table('nodes', function (Blueprint $table): void {
            $table->timestamp('booted_at')->nullable();
            $table->jsonb('running_servers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['booted_at', 'running_servers']);
        });

        Schema::dropIfExists('missed_starts');
    }
};
