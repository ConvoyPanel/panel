<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            // Whether the guest was running when the server was suspended, so that lifting the
            // suspension starts it again. Null for a server suspended before this was recorded.
            $table->boolean('is_started_on_unsuspend')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('is_started_on_unsuspend');
        });
    }
};
