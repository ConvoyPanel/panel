<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Guest settings an operator changed after the build (`cpu`, `onboot`, `agent`), as Proxmox
 * config values. A rebuild makes the guest again from its image, and these go on top of the
 * image's own, so the change outlives it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->json('hardware_overrides')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('hardware_overrides');
        });
    }
};
