<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When an installation last sent a heartbeat itself, and to which address. The
 * last-seen time beside it is also set when the panel asks it, so it doesn't
 * say whether the installation still finds the panel.
 */
return new class extends Migration
{
    private const PREFIXES = ['nodes' => 'agent_', 'relays' => ''];

    public function up(): void
    {
        foreach (self::PREFIXES as $table => $prefix) {
            Schema::table($table, function (Blueprint $table) use ($prefix): void {
                $table->timestamp("{$prefix}last_heartbeat_at")->nullable();
                $table->string("{$prefix}heartbeat_url")->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::PREFIXES as $table => $prefix) {
            Schema::table($table, function (Blueprint $table) use ($prefix): void {
                $table->dropColumn(["{$prefix}last_heartbeat_at", "{$prefix}heartbeat_url"]);
            });
        }
    }
};
