<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Addresses generated or minted from a block that hands out single addresses were stored as
     * /32 (or /128) instead of the block's own prefix, and that is what reached the guest's
     * ipconfig. Linux copes with a /32 and an off-subnet gateway; Windows refuses it, so
     * cloudbase-init left the adapter on DHCP.
     *
     * Only rows still at the full length are changed. An imported address keeps the prefix the
     * guest had.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            UPDATE addresses a
            SET prefix_length = b.prefix_length_from::text
            FROM address_blocks b
            WHERE a.address_block_id = b.id
              AND b.prefix_length_to = CASE WHEN family(b.base_ip::inet) = 4 THEN 32 ELSE 128 END
              AND b.prefix_length_from < b.prefix_length_to
              AND a.prefix_length = b.prefix_length_to::text
            SQL);
    }

    public function down(): void
    {
        // Not reversible: a /32 on a shared segment was never right.
    }
};
