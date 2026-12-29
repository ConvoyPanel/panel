<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null while the usage counts from the server's creation.
        Schema::table('servers', function (Blueprint $table): void {
            $table->timestamp('bandwidth_period_started_at')->nullable();
        });

        Schema::create('bandwidth_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->unsignedBigInteger('usage');
            // -1 for unlimited, like the server's own.
            $table->bigInteger('limit');

            $table->index(['server_id', 'ended_at']);
            $table->index('ended_at');
        });

        // The last reset of every server there is: its reset day, this month or the one before. A
        // reset runs at 00:05, so one that is due in these five minutes hasn't happened.
        DB::update(<<<'SQL'
            update servers
            set bandwidth_period_started_at = greatest(servers.created_at, case
                when resets.this_month <= resets.until then resets.this_month
                else resets.last_month
            end)
            from (
                select
                    id,
                    until,
                    month + (least(day, extract(day from month + interval '1 month' - interval '1 day')) - 1) * interval '1 day' as this_month,
                    month - interval '1 month' + (least(day, extract(day from month - interval '1 day')) - 1) * interval '1 day' as last_month
                from (
                    select
                        id,
                        coalesce(bandwidth_reset_day, extract(day from created_at)) as day,
                        cast(? as timestamp) as until,
                        date_trunc('month', cast(? as timestamp)) as month
                    from servers
                ) as days
            ) as resets
            where resets.id = servers.id
            SQL, [$until = now()->subMinutes(5)->toDateTimeString(), $until]);
    }

    public function down(): void
    {
        Schema::dropIfExists('bandwidth_periods');

        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('bandwidth_period_started_at');
        });
    }
};
