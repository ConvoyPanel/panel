<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Repairs the blocks the 5.x upgrade built from address pools. It got two things wrong:
 *
 * - It grouped a pool's addresses by gateway, prefix and MAC but not by subnet, so addresses from
 *   several subnets under one gateway landed in one block whose range held only the first.
 * - It gave each block an output prefix equal to its subnet prefix, so a /29 pool became one /29
 *   unit instead of eight single addresses. The block counted one unit while holding several
 *   assigned addresses, and its gateway sat inside that unit, so every save of it failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $this->splitAddressesOutsideTheirBlock();
            $this->handOutSingleAddresses();
        });
    }

    /**
     * Moves each address outside its block's range into a block for its own subnet, a copy of the
     * one it was in. A /32 pool of scattered addresses becomes one /32 block per address.
     */
    private function splitAddressesOutsideTheirBlock(): void
    {
        $strays = DB::select(<<<'SQL'
            SELECT a.id, b.id AS block_id,
                   host(network(set_masklen(a.ip, b.prefix_length_from))) AS base_ip
            FROM addresses a
            JOIN address_blocks b ON b.id = a.address_block_id
            WHERE NOT (a.ip <<= network(set_masklen(b.base_ip, b.prefix_length_from)))
            ORDER BY a.ip
            SQL);

        foreach (collect($strays)->groupBy(fn (stdClass $row): string => "{$row->block_id}|{$row->base_ip}") as $rows) {
            $first = $rows->first();
            /** @var stdClass $block */
            $block = DB::table('address_blocks')->find($first->block_id);

            $newBlockId = DB::table('address_blocks')->insertGetId([
                'address_block_group_id' => $block->address_block_group_id,
                'name' => "Migrated Block ({$first->base_ip}/{$block->prefix_length_from})",
                'description' => $block->description,
                'base_ip' => $first->base_ip,
                'gateway' => $block->gateway,
                'mac_address' => $block->mac_address,
                'prefix_length_from' => $block->prefix_length_from,
                'prefix_length_to' => $block->prefix_length_to,
            ]);

            DB::table('addresses')
                ->whereIn('id', $rows->pluck('id'))
                ->update(['address_block_id' => $newBlockId]);
        }
    }

    /**
     * A block whose output prefix equals its source prefix has one unit, at its base IP. Any
     * address in it at another IP shows it was meant to hand out single addresses.
     */
    private function handOutSingleAddresses(): void
    {
        DB::statement(<<<'SQL'
            UPDATE address_blocks b
            SET prefix_length_to = CASE WHEN family(b.base_ip) = 4 THEN 32 ELSE 128 END
            WHERE b.prefix_length_from = b.prefix_length_to
              AND b.prefix_length_to < CASE WHEN family(b.base_ip) = 4 THEN 32 ELSE 128 END
              AND EXISTS (
                  SELECT 1 FROM addresses a
                  WHERE a.address_block_id = b.id
                    AND host(a.ip) <> host(b.base_ip)
              )
            SQL);
    }

    public function down(): void
    {
        // Not reversible: neither state was ever right.
    }
};
