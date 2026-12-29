<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            // Off for the networks there are: their servers may depend on reaching each other.
            $table->boolean('is_isolated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('network_interfaces', function (Blueprint $table): void {
            $table->dropColumn('is_isolated');
        });
    }
};
