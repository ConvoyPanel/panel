<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The uuids that are still `char(36)` become `uuid`, like every newer table's,
 * and the audit log's IP becomes `inet`, like an address's. Postgres then
 * compares them by value rather than by how they were written.
 *
 * A stored value that isn't one stops the migration with the rows named.
 */
return new class extends Migration
{
    private const UUIDS = [
        'servers.uuid',
        'servers.smbios_uuid',
        'users.uuid',
        'backups.uuid',
        'iso_library.uuid',
    ];

    public function up(): void
    {
        $uuid = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';
        $problems = [];

        foreach (self::UUIDS as $key) {
            [$table, $column] = explode('.', $key);
            $bad = DB::table($table)
                ->whereNotNull($column)
                ->whereRaw("trim({$column}) !~* ?", [$uuid])
                ->orderBy('id')
                ->limit(10)
                ->pluck($column, 'id');

            if ($bad->isNotEmpty()) {
                // trim(): a char(36) pads a shorter value with spaces.
                $problems[] = "{$key} ".$bad->map(fn ($value, $id): string => "{$id} (\"".trim($value).'")')->implode(', ');
            }
        }

        $badIps = DB::table('audit_logs')
            ->whereRaw("trim(coalesce(ip, '')) <> ''")
            ->whereRaw("trim(ip) !~* '^[0-9a-f.:]+\$'")
            ->orderBy('id')
            ->limit(10)
            ->pluck('ip', 'id');

        if ($badIps->isNotEmpty()) {
            $problems[] = 'audit_logs.ip '.$badIps->map(fn ($value, $id): string => "{$id} (\"{$value}\")")->implode(', ');
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'These rows hold a value that isn\'t a UUID or an IP address: '.implode('; ', $problems)
                .'. Correct them, then run the migrations again.'
            );
        }

        foreach (self::UUIDS as $key) {
            [$table, $column] = explode('.', $key);
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE uuid USING trim({$column})::uuid");
        }

        DB::statement("ALTER TABLE audit_logs ALTER COLUMN ip TYPE inet USING NULLIF(trim(ip), '')::inet");
    }

    public function down(): void
    {
        foreach (self::UUIDS as $key) {
            [$table, $column] = explode('.', $key);
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE char(36) USING {$column}::text");
        }

        DB::statement('ALTER TABLE audit_logs ALTER COLUMN ip TYPE varchar(45) USING host(ip)');
    }
};
