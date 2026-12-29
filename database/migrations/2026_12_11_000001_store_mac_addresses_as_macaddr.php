<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An address block's MAC becomes a `macaddr`, like its addresses are `inet`.
 * Postgres then compares MACs by value, whatever case and separators they were
 * typed with, and refuses anything that isn't one.
 *
 * A MAC stored before this that isn't one stops the migration with the blocks
 * named, rather than being dropped: whoever set it should decide what it was
 * meant to be.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Separators removed, every MAC Postgres accepts is 12 hex digits.
        $hex = "regexp_replace(trim(mac_address), '[:.-]', '', 'g')";

        $invalid = DB::table('address_blocks')
            ->whereRaw("trim(coalesce(mac_address, '')) <> ''")
            ->whereRaw("{$hex} !~* '^[0-9a-f]{12}$'")
            ->orderBy('id')
            ->get(['id', 'name', 'base_ip', 'mac_address']);

        if ($invalid->isNotEmpty()) {
            $blocks = $invalid
                ->map(fn ($block): string => sprintf(
                    'block %d (%s) has "%s"',
                    $block->id,
                    $block->name ?? $block->base_ip,
                    $block->mac_address,
                ))
                ->implode('; ');

            throw new RuntimeException(
                "These address blocks have a MAC address that isn't one: {$blocks}. "
                .'Set each to a valid MAC address or to NULL in address_blocks.mac_address, then run the migrations again.'
            );
        }

        DB::statement("ALTER TABLE address_blocks ALTER COLUMN mac_address TYPE macaddr USING NULLIF({$hex}, '')::macaddr");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE address_blocks ALTER COLUMN mac_address TYPE varchar(255) USING mac_address::text');
    }
};
