<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A block added as 203.0.113.7/24 is 203.0.113.0/24 and behaves as such, so it's stored and
     * shown as that, like one added from now on.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            UPDATE address_blocks
            SET base_ip = host(network(set_masklen(base_ip, prefix_length_from)))::inet
            WHERE host(base_ip) <> host(network(set_masklen(base_ip, prefix_length_from)))
        SQL);
    }

    public function down(): void {}
};
