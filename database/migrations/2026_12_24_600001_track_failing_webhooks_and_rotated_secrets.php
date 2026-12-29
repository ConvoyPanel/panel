<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhooks', function (Blueprint $table): void {
            // Attempts that failed in a row, over every delivery, and when the first of them did.
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('failing_since')->nullable();
            // The secret before the last rotation, encrypted like the current one. Deliveries are
            // signed with both until it expires.
            $table->text('previous_secret')->nullable();
            $table->timestamp('previous_secret_expires_at')->nullable();
        });

        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->timestamp('next_attempt_at')->nullable();
            // Goes up when somebody sends the delivery again, so the retries of the time before
            // stop.
            $table->unsignedSmallInteger('round')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['next_attempt_at', 'round']);
        });

        Schema::table('webhooks', function (Blueprint $table): void {
            $table->dropColumn(['failed_attempts', 'failing_since', 'previous_secret', 'previous_secret_expires_at']);
        });
    }
};
