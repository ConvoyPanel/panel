<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            // Network shares get one as well: two nodes with the same share see the same backups.
            $table->renameColumn('pbs_target', 'remote_target');
        });

        Schema::table('backups', function (Blueprint $table): void {
            // The node it was made on. A server that moves leaves it there.
            $table->foreignId('node_id')->nullable()->constrained()->nullOnDelete();
        });

        // The hourly check of the archives corrects the ones of servers that moved within a cluster.
        DB::statement(<<<'SQL'
            update backups set node_id = coalesce(
                (
                    select servers.node_id from servers
                    join storage_to_node on storage_to_node.node_id = servers.node_id
                        and storage_to_node.storage_id = backups.storage_id
                    where servers.id = backups.server_id
                ),
                (select min(node_id) from storage_to_node where storage_id = backups.storage_id)
            )
            SQL);
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('node_id');
        });

        Schema::table('storages', function (Blueprint $table): void {
            $table->renameColumn('remote_target', 'pbs_target');
        });
    }
};
