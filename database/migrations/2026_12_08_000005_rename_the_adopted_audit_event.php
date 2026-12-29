<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `admin.server.adopted` is now `admin.server.imported`. AuditLog casts `event`
 * to the enum, so an old row with the removed case would break the audit log,
 * and a webhook subscribed by the old name would stop firing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('admin.server.adopted', 'admin.server.imported');
    }

    public function down(): void
    {
        $this->rename('admin.server.imported', 'admin.server.adopted');
    }

    private function rename(string $from, string $to): void
    {
        DB::table('audit_logs')->where('event', $from)->update(['event' => $to]);

        DB::table('webhooks')->orderBy('id')->each(function (object $webhook) use ($from, $to) {
            $events = json_decode($webhook->events, true);

            if (! is_array($events) || ! in_array($from, $events, true)) {
                return;
            }

            $events = array_values(array_unique(array_map(fn (string $event): string => $event === $from ? $to : $event, $events)));

            DB::table('webhooks')->where('id', $webhook->id)->update(['events' => json_encode($events)]);
        });
    }
};
