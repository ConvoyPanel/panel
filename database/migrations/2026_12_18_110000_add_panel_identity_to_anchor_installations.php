<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What each installation's heartbeat says about the panel's identity: the id
 * of the key it has pinned (null for none), how its last connection to the
 * panel was verified (ca, pinned, off or plain) and the certificate that
 * connection presented. Null until a heartbeat from an Anchor that reports
 * them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('agent_panel_key', 16)->nullable();
            $table->string('agent_panel_tls_mode', 16)->nullable();
            $table->string('agent_panel_certificate_sha256', 64)->nullable();
        });

        Schema::table('relays', function (Blueprint $table): void {
            $table->string('panel_key', 16)->nullable();
            $table->string('panel_tls_mode', 16)->nullable();
            $table->string('panel_certificate_sha256', 64)->nullable();
        });

        EnumCheck::sync('nodes', 'agent_panel_tls_mode', ['ca', 'pinned', 'off', 'plain']);
        EnumCheck::sync('relays', 'panel_tls_mode', ['ca', 'pinned', 'off', 'plain']);
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['agent_panel_key', 'agent_panel_tls_mode', 'agent_panel_certificate_sha256']);
        });

        Schema::table('relays', function (Blueprint $table): void {
            $table->dropColumn(['panel_key', 'panel_tls_mode', 'panel_certificate_sha256']);
        });
    }
};
