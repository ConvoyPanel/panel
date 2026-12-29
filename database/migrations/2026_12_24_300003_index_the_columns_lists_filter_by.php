<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Postgres indexes no foreign key by itself, so each of these was a scan of the whole table. */
return new class extends Migration
{
    private const COLUMNS = [
        'backups' => ['server_id', 'storage_id'],
        'server_disks' => ['storage_id'],
        'addresses' => ['server_id'],
        'servers' => ['user_id', 'node_id', 'storage_id'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns): void {
                foreach ($columns as $column) {
                    $blueprint->index($column);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns): void {
                foreach ($columns as $column) {
                    $blueprint->dropIndex([$column]);
                }
            });
        }
    }
};
