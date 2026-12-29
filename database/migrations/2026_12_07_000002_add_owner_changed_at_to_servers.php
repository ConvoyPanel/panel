<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a server last changed owner, null when it never has.
 *
 * The client activity feed starts here, so a new owner doesn't see what the previous one did on
 * the server or whom they shared it with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->timestamp('owner_changed_at')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('owner_changed_at');
        });
    }
};
