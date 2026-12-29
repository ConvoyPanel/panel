<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * An image no longer states the vCPUs and memory it needs. Only the disk is a floor, because a
 * server can't be built on a disk smaller than the image's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('image_definitions', function (Blueprint $table): void {
            $table->dropColumn(['minimum_cores', 'minimum_memory']);
        });
    }

    public function down(): void
    {
        Schema::table('image_definitions', function (Blueprint $table): void {
            $table->unsignedInteger('minimum_cores')->nullable();
            $table->unsignedBigInteger('minimum_memory')->nullable();
        });
    }
};
