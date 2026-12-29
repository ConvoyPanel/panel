<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A suspended account can't sign in, and its servers are suspended with it. A server
 * suspended because its owner was is told apart from one an admin suspended on its own,
 * so lifting the account's suspension lifts only the first kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('suspended_at')->nullable();
        });

        Schema::table('servers', function (Blueprint $table): void {
            $table->boolean('is_suspended_with_owner')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('is_suspended_with_owner');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('suspended_at');
        });
    }
};
