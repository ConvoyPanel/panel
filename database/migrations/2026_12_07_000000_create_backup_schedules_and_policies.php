<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring backups, from two sides.
 *
 * A schedule belongs to one server and its owner runs it. A policy belongs to
 * the panel: an admin points it at every node or at a few, and it backs up every
 * server on them. Clients may change or turn off a policy on their own server
 * only where the admin allowed it, and what they changed is an override row
 * keyed by (policy, server), so the policy itself never forks.
 *
 * Every row that runs on a clock carries `next_run_at`, written when the cadence
 * is set and again after each run. The runner then asks one indexed question a
 * minute ("what is due?") instead of evaluating every cadence against the time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_schedules', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $this->cadence($table);
            $table->unsignedSmallInteger('keep');
            $table->string('mode', 16);
            $table->string('compression_type', 16);
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['is_enabled', 'next_run_at']);
        });

        Schema::create('backup_policies', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            $table->string('name', 40);
            $this->cadence($table);
            $table->unsignedSmallInteger('keep');
            $table->string('mode', 16);
            $table->string('compression_type', 16);
            // False means the nodes in backup_policy_node, and only those.
            $table->boolean('applies_to_all_nodes')->default(true);
            $table->boolean('clients_can_change')->default(false);
            $table->boolean('clients_can_disable')->default(false);
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('next_run_at')->nullable();
            // Doubles as the key of the last run: every backup it started carries
            // it as `scheduled_for`, which is how the list counts what failed.
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['is_enabled', 'next_run_at']);
        });

        Schema::create('backup_policy_node', function (Blueprint $table): void {
            $table->foreignId('backup_policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();

            $table->primary(['backup_policy_id', 'node_id']);
        });

        Schema::create('backup_policy_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backup_policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            // A null frequency means the client changed nothing and the policy's
            // own cadence and keep count apply.
            $table->string('frequency', 16)->nullable();
            $table->json('weekdays')->nullable();
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->string('time', 5)->nullable();
            $table->unsignedSmallInteger('keep')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->unique(['backup_policy_id', 'server_id']);
            $table->index('next_run_at');
        });

        Schema::table('backups', function (Blueprint $table): void {
            $table->string('trigger', 16)->default('manual')->after('name');
            $table->foreignId('backup_schedule_id')->nullable()->after('trigger')
                ->constrained()->nullOnDelete();
            $table->foreignId('backup_policy_id')->nullable()->after('backup_schedule_id')
                ->constrained()->nullOnDelete();
            $table->timestamp('scheduled_for')->nullable()->after('backup_policy_id');

            $table->index(['backup_policy_id', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->dropIndex(['backup_policy_id', 'scheduled_for']);
            $table->dropConstrainedForeignId('backup_policy_id');
            $table->dropConstrainedForeignId('backup_schedule_id');
            $table->dropColumn(['trigger', 'scheduled_for']);
        });

        Schema::dropIfExists('backup_policy_overrides');
        Schema::dropIfExists('backup_policy_node');
        Schema::dropIfExists('backup_policies');
        Schema::dropIfExists('backup_schedules');
    }

    /**
     * When something runs: a frequency, the days it applies to, and a UTC time
     * of day. See App\Support\Backups\BackupCadence.
     */
    private function cadence(Blueprint $table): void
    {
        $table->string('frequency', 16);
        // ISO weekdays (1 = Monday) for a weekly cadence.
        $table->json('weekdays')->nullable();
        // 1 to 28 for a monthly cadence, so every month has the day.
        $table->unsignedTinyInteger('day_of_month')->nullable();
        // HH:MM, UTC.
        $table->string('time', 5);
    }
};
