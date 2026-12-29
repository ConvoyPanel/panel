<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            // Bytes a backup added to a backup server. Null where that isn't known, and its full
            // size counts.
            $table->unsignedBigInteger('added_size')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->dropColumn('added_size');
        });
    }
};
