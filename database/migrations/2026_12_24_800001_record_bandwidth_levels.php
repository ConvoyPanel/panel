<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How much of its monthly bandwidth a server had used the last time that was recorded, in the
 * steps somebody is told about: 0, 80 or 100 percent. And the highest one its owner was emailed
 * about this month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->unsignedSmallInteger('bandwidth_level')->default(0);
            $table->unsignedSmallInteger('bandwidth_emailed_level')->default(0);
        });

        // Servers that are there already keep quiet about the month they are in, or the update
        // would email every owner whose server is past 80%.
        DB::statement(<<<'SQL'
            UPDATE servers
            SET bandwidth_level = CASE WHEN bandwidth_usage >= bandwidth_limit THEN 100 ELSE 80 END,
                bandwidth_emailed_level = CASE WHEN bandwidth_usage >= bandwidth_limit THEN 100 ELSE 80 END
            WHERE bandwidth_limit > 0 AND bandwidth_usage >= bandwidth_limit * 0.8
            SQL);
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['bandwidth_level', 'bandwidth_emailed_level']);
        });
    }
};
