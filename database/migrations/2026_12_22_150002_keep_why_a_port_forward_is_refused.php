<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* What the node's agent said about a forward it left out. Null while it is in place. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('port_forwards', function (Blueprint $table): void {
            $table->string('refused_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('port_forwards', function (Blueprint $table): void {
            $table->dropColumn('refused_reason');
        });
    }
};
