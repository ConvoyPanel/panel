<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enrollment now checks which address reaches a node while `anchor enroll`
 * waits for the reply, so a node no longer keeps a list of addresses to try
 * after its agent starts. A node still waiting on that list keeps the address
 * it has.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('address_candidates');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->json('address_candidates')->nullable()->after('fqdn');
        });
    }
};
