<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Anchor ignores settings whose revision it has already applied, also after
 * its config file was edited by hand. This number is part of the revision, so
 * raising it has the node apply them once more.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->unsignedInteger('agent_settings_resent')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('agent_settings_resent');
        });
    }
};
