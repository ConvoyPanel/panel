<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            // The backup server, datastore and namespace. Two clusters with the same one see each
            // other's backups.
            $table->string('pbs_target', 512)->nullable()->index();
            // Which backups Proxmox keeps on it, when it deletes any by itself.
            $table->string('pve_retention', 512)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            $table->dropColumn(['pbs_target', 'pve_retention']);
        });
    }
};
