<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The image a server was last installed from, kept on the server.
 *
 * Deployments already record it, but deployment history is pruned after
 * `deployments.retention_period` days, so a server older than that had no
 * answer to "what OS is this?". Both ids are nullable and survive the image
 * being deleted as null: a server built from a removed image is still a server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->foreignId('image_definition_id')->nullable()->after('network_interface_id')->constrained()->nullOnDelete();
            $table->foreignId('image_version_id')->nullable()->after('image_definition_id')->constrained()->nullOnDelete();
        });

        // Copy what the remaining history knows: the newest install, reinstall or import
        // that named an image and did not fail. Walking oldest first lets the newest win.
        DB::table('deployments')
            ->whereNotNull('image_definition_id')
            ->whereIn('type', ['install', 'reinstall', 'import'])
            ->where('status', '!=', 'failed')
            ->orderBy('id')
            ->each(function (object $deployment): void {
                DB::table('servers')->where('id', $deployment->server_id)->update([
                    'image_definition_id' => $deployment->image_definition_id,
                    'image_version_id' => $deployment->image_version_id,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('image_version_id');
            $table->dropConstrainedForeignId('image_definition_id');
        });
    }
};
