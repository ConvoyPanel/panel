<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every server holds every address it uses now: the import wizard won't import
 * a guest whose addresses Convoy can't see, and every address it can see is
 * claimed or removed. So Convoy writes every server's `ipconfig0`, and the flag
 * that let it skip some has nothing left to say.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('ipconfig_managed');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->boolean('ipconfig_managed')->default(true);
        });
    }
};
