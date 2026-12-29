<?php

use App\Console\Commands\Anchor\CheckInAnchorsCommand;
use App\Console\Commands\Anchor\PollAnchorLivenessCommand;
use App\Console\Commands\Backup\CheckBackupArchivesCommand;
use App\Console\Commands\Backup\RunDueBackupSchedulesCommand;
use App\Console\Commands\Maintenance\CheckForUpdatesCommand;
use App\Console\Commands\Maintenance\PruneAuditLogsCommand;
use App\Console\Commands\Maintenance\PruneDeploymentsCommand;
use App\Console\Commands\Maintenance\PruneImageUploadsCommand;
use App\Console\Commands\Maintenance\PruneOrphanedBackupsCommand;
use App\Console\Commands\Maintenance\PruneUsersCommand;
use App\Console\Commands\Maintenance\ResumeLostBackupsCommand;
use App\Console\Commands\Maintenance\ResumeLostRestoresCommand;
use App\Console\Commands\Maintenance\UndoLostMigrationsCommand;
use App\Console\Commands\Node\CatchUpNodesCommand;
use App\Console\Commands\Node\CheckClusterFirewallsCommand;
use App\Console\Commands\Node\CheckNodeVersionsCommand;
use App\Console\Commands\Node\PollNodeStatusesCommand;
use App\Console\Commands\Node\SyncPortForwardsCommand;
use App\Console\Commands\Server\CheckPendingChangesCommand;
use App\Console\Commands\Server\RecordGuestIdentitiesCommand;
use App\Console\Commands\Server\ResetUsagesCommand;
use App\Console\Commands\Server\SweepProvisioningRunsCommand;
use App\Console\Commands\Server\UpdateRateLimitsCommand;
use App\Console\Commands\Server\UpdateUsagesCommand;
use App\Jobs\Maintenance\RecordWorkerRunJob;
use App\Jobs\Server\StartQueuedMigrationsJob;
use App\Jobs\Telemetry\SendTelemetryReportJob;
use App\Models\AnchorEnrollmentKey;
use App\Models\BandwidthPeriod;
use App\Models\QueuedMigration;
use App\Models\SessionRecord;
use App\Models\WebhookDelivery;
use App\Services\Admin\BackgroundJobs;
use App\Services\Nodes\NodeChangePause;
use App\Services\Telemetry\TelemetryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\PruneCommand;
use Illuminate\Support\Facades\Schedule;

// Everything below that may change something on a node has this. While the database can't answer,
// nothing is changed either.
$nodeChangesPaused = fn (NodeChangePause $pause) => rescue(fn (): bool => $pause->isActive(), true, report: false);

// What the dashboard goes by to say that background jobs have stopped.
Schedule::call(function (BackgroundJobs $jobs) {
    $jobs->schedulerRan();
    RecordWorkerRunJob::dispatch();
})->name('background-jobs:record')->everyMinute();

// A batch with a job that failed never counts as finished, so those go by age.
Schedule::command('queue:prune-batches', ['--unfinished' => 72, '--cancelled' => 72])->daily();
Schedule::command('queue:prune-failed')->daily();

// Capture admin-overview metrics into VictoriaMetrics for dashboard deltas/sparklines. The command
// self-skips when VM is unconfigured, so this is a no-op on installs without it.
if (config('metrics.victoriametrics.url')) {
    Schedule::command('metrics:snapshot')->hourly();
}

// Garbage-collect session metadata rows whose underlying session has aged out (see
// SessionRecord::prunable) so the table stays bounded even for sessions never listed.
Schedule::command(PruneCommand::class, ['--model' => [SessionRecord::class]])->daily();

// An expired token can never authenticate again; drop it a day after it lapses.
Schedule::command('sanctum:prune-expired', ['--hours' => 24])->daily();

// Webhook deliveries are kept for WebhookDelivery::RETENTION_DAYS, then dropped.
Schedule::command(PruneCommand::class, ['--model' => [WebhookDelivery::class]])->daily();

// What servers used in finished months, after BandwidthPeriod::RETENTION_YEARS.
Schedule::command(PruneCommand::class, ['--model' => [BandwidthPeriod::class]])->daily();

// Every visit to Add node cuts an enrollment key. Those that let nothing in go a day after they end.
Schedule::command(PruneCommand::class, ['--model' => [AnchorEnrollmentKey::class]])->daily();

if (config('deployments.stuck_age') || config('deployments.retention_period')) {
    Schedule::command(PruneDeploymentsCommand::class)->hourly()->skip($nodeChangesPaused);
}

// A migration whose job was lost keeps the server's old VM stopped, so this doesn't wait for the
// hourly command above.
Schedule::command(UndoLostMigrationsCommand::class)->everyFiveMinutes()->withoutOverlapping(5)->skip($nodeChangesPaused);

// The same for backups, which go on in Proxmox without their job.
Schedule::command(ResumeLostBackupsCommand::class)->everyFiveMinutes()->withoutOverlapping(5)->skip($nodeChangesPaused);

// And for restores, whose servers stay closed until somebody sees them through.
Schedule::command(ResumeLostRestoresCommand::class)->everyFiveMinutes()->withoutOverlapping(5)->skip($nodeChangesPaused);

// Servers that move one after another: one that was busy at its turn, or whose node was away.
Schedule::job(new StartQueuedMigrationsJob)->everyMinute()
    ->when(fn () => QueuedMigration::query()->exists())
    ->skip($nodeChangesPaused);

// Client backup schedules and admin backup policies. Every minute because a
// schedule names a minute; the command only reads rows whose next run has come,
// so a quiet minute is one indexed query.
Schedule::command(RunDueBackupSchedulesCommand::class)->everyMinute()->withoutOverlapping(5)->skip($nodeChangesPaused);

// Whether finished backups still have an archive: a retention rule of the storage or somebody at
// the node can delete one.
Schedule::command(CheckBackupArchivesCommand::class)->hourly()->withoutOverlapping(5);

if (config('backups.prune_age')) {
    // Every 30 minutes, run the backup pruning command so that any abandoned backups can be deleted.
    Schedule::command(PruneOrphanedBackupsCommand::class)->everyThirtyMinutes()->skip($nodeChangesPaused);
}

// Audit log retention. Not Laravel's generic PruneCommand: events the AuditEvent catalog marks
// as retained forever are exempt, which a `prunable()` scope cannot express per-event.
// An upload that was started and never finished is several gigabytes of a disk
// that nothing references and no screen lists, so nobody would ever find it by
// looking. Hourly, because the bytes are the cost, not the row.
Schedule::command(PruneImageUploadsCommand::class)->hourly();

if (config('audit.prune_days')) {
    Schedule::command(PruneAuditLogsCommand::class)->daily();
}

// Node reachability (see docs/node-status-plan.md). The panel reads only what this
// writes -- checking live state per request costs one PVE call per row, and an
// unreachable node burns the whole connect timeout rather than failing fast.
// `withoutOverlapping` so a fleet that is slow to answer never piles passes up.
Schedule::command(PollNodeStatusesCommand::class)->everyMinute()->withoutOverlapping(5);

// Whether each scope's datacenter firewall is on, for the notice that asks an admin to turn it on.
// It changes only when someone changes it, so a quarter-hour is soon enough.
Schedule::command(CheckClusterFirewallsCommand::class)->everyFifteenMinutes()->withoutOverlapping(5);

// The VM UUID of servers from before it was recorded. Only those are looked at, so on most
// installs this finds nothing to do.
Schedule::command(RecordGuestIdentitiesCommand::class)->hourly()->withoutOverlapping(5);

// Compares every node with the firewall policies and copies the server tags it misses. Changes
// are sent as they are made; this catches the ones that failed and what was changed by hand.
Schedule::command(CatchUpNodesCommand::class)->everyFifteenMinutes()->withoutOverlapping(5)->skip($nodeChangesPaused);

// Each node's Proxmox VE version and the updates its repositories have, for the nodes list.
Schedule::command(CheckNodeVersionsCommand::class)->everyFifteenMinutes()->withoutOverlapping(5);

// Servers with changes that wait for a restart, for one nobody has open while it restarts.
Schedule::command(CheckPendingChangesCommand::class)->everyFiveMinutes()->withoutOverlapping(5);

// Anchors normally push heartbeats, so this only picks up the ones that have gone
// quiet -- an Anchor that cannot reach the panel but is reachable *from* it would
// otherwise sit at "Offline" forever. Same reasoning as node polling: the admin
// list must never probe per row, so a background pass keeps it truthful instead.
Schedule::command(PollAnchorLivenessCommand::class)->everyMinute()->withoutOverlapping(5);

// An Anchor that no longer calls in may have the panel's old address and nothing there to tell it
// the new one, so the panel tells it.
Schedule::command(CheckInAnchorsCommand::class)->everyMinute()->withoutOverlapping(5);

// Port forwards are pushed when they change; this catches a push that failed or
// a change made without one (an address moved, a server migrated). A node whose
// agent already has the current set is skipped without a request.
Schedule::command(SyncPortForwardsCommand::class)->everyFiveMinutes()->withoutOverlapping(5)->skip($nodeChangesPaused);

// Whether newer releases of the panel and Anchor exist. Same rule as the pollers above:
// the admin area reads only what this writes, so nothing an admin loads ever
// waits on GitHub. Hourly is far below the API's rate limit and well inside how
// quickly anyone needs to hear about a release.
Schedule::command(CheckForUpdatesCommand::class)->hourly()->withoutOverlapping(5);

// Provisioner snippets hold customer field values on a node, so one the guest
// never reported back on comes off within a minute of its deadline.
Schedule::command(SweepProvisioningRunsCommand::class)->everyMinute()->withoutOverlapping(5)->skip($nodeChangesPaused);

// The anonymous daily report (docs/telemetry.md). Checked every minute, but due in only one of
// them: each install takes its own minute of the UTC day from its random id, which spreads the
// console's load over 24 hours. Not registered at all when the environment turns telemetry off.
if (config('convoy.telemetry.enabled') && config('convoy.telemetry.url')) {
    Schedule::job(new SendTelemetryReportJob)
        ->everyMinute()
        ->name('telemetry:report')
        ->when(fn (TelemetryService $telemetry): bool => $telemetry->isDue(CarbonImmutable::now()));
}

// Bandwidth quota + rate limiting (see docs/bandwidth-rate-limiting-plan.md).
// Usage must accumulate for quotas to ever trip, so all three run together:
// accumulate usage, reset it on each server's monthly anniversary, and reconcile
// the resulting speed caps / overage penalties onto the VMs' NICs.
Schedule::command(UpdateUsagesCommand::class)->everyFiveMinutes();
Schedule::command(ResetUsagesCommand::class)->dailyAt('00:05');
Schedule::command(UpdateRateLimitsCommand::class)->everyTenMinutes()->skip($nodeChangesPaused);

// Schedule::command(PruneUsersCommand::class)->daily();
