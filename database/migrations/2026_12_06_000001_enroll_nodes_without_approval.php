<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enrolling a host creates its node straight away, so the approval queue goes.
 *
 * - `nodes.tls_ca` holds the Proxmox cluster CA the agent reported, for
 *   verifying TLS to a host whose certificate the system trust store rejects.
 * - Enrollment keys carry the tags a node gets when it enrolls with one.
 * - `anchor_enrollments` held machines waiting for approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->text('tls_ca')->nullable();
        });

        Schema::table('anchor_enrollment_keys', function (Blueprint $table): void {
            $table->jsonb('tags')->default('[]');
        });

        Schema::dropIfExists('anchor_enrollments');
    }

    public function down(): void
    {
        Schema::create('anchor_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('mode');
            $table->text('secret');
            $table->foreignId('enrollment_key_id')->nullable()
                ->constrained('anchor_enrollment_keys')->nullOnDelete();
            $table->json('reported_facts')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('version')->nullable();
            $table->unsignedSmallInteger('protocol_min')->nullable();
            $table->unsignedSmallInteger('protocol_max')->nullable();
            $table->json('capabilities')->nullable();
            $table->timestamps();
        });

        Schema::table('anchor_enrollment_keys', function (Blueprint $table): void {
            $table->dropColumn('tags');
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('tls_ca');
        });
    }
};
