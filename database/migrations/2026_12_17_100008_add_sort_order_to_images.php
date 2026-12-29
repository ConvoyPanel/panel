<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Where an image group, and an image within its group, comes in the lists. Lower first; ties
 * sort by name, so every row at 0 keeps the alphabetical order there was before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('image_groups', function (Blueprint $table): void {
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        Schema::table('image_definitions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('image_groups', function (Blueprint $table): void {
            $table->dropColumn('sort_order');
        });

        Schema::table('image_definitions', function (Blueprint $table): void {
            $table->dropColumn('sort_order');
        });
    }
};
