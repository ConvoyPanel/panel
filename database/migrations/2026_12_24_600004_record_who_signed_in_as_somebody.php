<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The account staff were in when they did it. The actor is whoever of the staff did.
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('acted_as_id')->nullable()->index();
            $table->string('acted_as_label')->nullable();
        });

        Schema::table('session_records', function (Blueprint $table): void {
            $table->foreignId('staff_id')->nullable()->constrained('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('session_records', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('staff_id');
        });

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropColumn(['acted_as_id', 'acted_as_label']);
        });
    }
};
