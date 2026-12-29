<?php

namespace App\Providers;

use App\Data\Server\Bandwidth\BandwidthUsageData;
use App\Data\Server\ServerLimitsData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Webhook\WebhookEvent;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Jobs\FailingJobs;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Support\ServiceProvider;

/**
 * The webhook events that don't come from the audit log: a server that was made, changed or
 * deleted, whoever did it, and work that finishes after the request that started it.
 */
class WebhookServiceProvider extends ServiceProvider
{
    /** What `server.updated` is sent for. The rest of the row has an event of its own, or is the panel's. */
    private const SERVER_SETTINGS = [
        'name', 'description', 'hostname', 'external_id', 'user_id', 'tags',
        'cpu', 'memory', 'disk', 'bandwidth_limit', 'backup_count_limit', 'backup_size_limit',
        'speed_limit', 'overage_penalty', 'bandwidth_reset_day', 'vlan_tag',
    ];

    public function register(): void
    {
        $this->app->singleton(FailingJobs::class);
    }

    public function boot(): void
    {
        Server::created(fn (Server $server) => $this->webhooks()->notify(WebhookEvent::SERVER_CREATED, $server));
        Server::deleted(fn (Server $server) => $this->webhooks()->notify(WebhookEvent::SERVER_DELETED, $server, [
            // Its months are gone with it.
            'bandwidth' => [...BandwidthUsageData::current($server)->toArray(), 'to' => now()->toAtomString()],
        ]));

        Server::updated(function (Server $server): void {
            $changed = array_values(array_intersect(self::SERVER_SETTINGS, $server->getChangedAttributeNames()));

            if ($changed !== []) {
                $this->webhooks()->notify(WebhookEvent::SERVER_UPDATED, $server, ['changed' => ServerLimitsData::namesOf($changed)]);
            }
        });

        $jobs = $this->app->make(FailingJobs::class);
        $jobs->listen();

        Deployment::updated(function (Deployment $deployment) use ($jobs): void {
            if ($deployment->wasChanged('status') && $deployment->status->isTerminal()) {
                // The update that ends a restore can clear the context too.
                $backup = $deployment->getOriginal('context')['backup'] ?? null;

                $jobs->whenExplained(fn () => $this->deploymentEnded($deployment->id, $backup));
            }
        });

        // A backup is finished once, when completed_at is first set; error_code says how.
        Backup::updated(function (Backup $backup): void {
            if ($backup->wasChanged('completed_at') && $backup->getOriginal('completed_at') === null) {
                $this->backupEnded($backup);
            }
        });

        // A scheduled backup that couldn't start. One that was found on a storage isn't news.
        Backup::created(function (Backup $backup): void {
            if ($backup->completed_at !== null && $backup->error_code !== null) {
                $this->backupEnded($backup);
            }
        });
    }

    private function backupEnded(Backup $backup): void
    {
        [$event, $former] = $backup->error_code === null
            ? [WebhookEvent::BACKUP_COMPLETED, WebhookEvents::SERVER_BACKUP_COMPLETED]
            : [WebhookEvent::BACKUP_FAILED, WebhookEvents::SERVER_BACKUP_FAILED];

        $details = ['backup' => [
            'uuid' => $backup->uuid,
            'name' => $backup->name,
            'size' => $backup->size,
            'added_size' => $backup->added_size,
            'error_code' => $backup->error_code?->value,
            'error_message' => $backup->error_message,
        ]];

        $this->webhooks()->notify($event, $backup->server, $details);
        $this->webhooks()->dispatch($former, ['server' => WebhookDispatcher::server($backup->server), ...$details]);
    }

    /** @param  ?array{uuid?: ?string, name?: ?string}  $backup  the one that was restored */
    private function deploymentEnded(int $id, ?array $backup): void
    {
        // Read again: this can run after the update, and the server may have changed with it.
        $deployment = Deployment::query()->with('server')->find($id);

        if ($deployment === null || ! $deployment->status->isTerminal()) {
            return;
        }

        $isDone = $deployment->status === DeploymentStatus::COMPLETED;

        [$event, $former] = match (true) {
            // It ended before it changed anything, so nothing about the server failed.
            $deployment->type === DeploymentType::REINSTALL && $deployment->isCancelRequested() => [WebhookEvent::SERVER_REINSTALL_CANCELED, null],
            default => self::eventsFor($deployment->type, $isDone),
        };

        if ($event === null) {
            return;
        }

        $server = $deployment->server;
        // The last one. A move goes on after it couldn't delete the old VM, and can still fail.
        $failedStep = $isDone ? null : $deployment->steps()->where('status', DeploymentStatus::FAILED)->reorder('sequence', 'desc')->orderByDesc('id')->first();

        $details = ['deployment' => [
            'id' => $deployment->id,
            'type' => $deployment->type->value,
            'status' => $deployment->status->value,
            'failed_step' => $failedStep?->name,
            'error_code' => $failedStep?->error_code,
            'error_message' => $failedStep?->error_message,
        ]];

        $this->webhooks()->notify($event, $server, [
            ...$details,
            ...match ($deployment->type) {
                DeploymentType::MIGRATE => ['node' => WebhookDispatcher::node($server->node)],
                // Without the panel's own ID of it.
                DeploymentType::RESTORE => ['backup' => $backup === null ? null : ['uuid' => $backup['uuid'] ?? null, 'name' => $backup['name'] ?? null]],
                default => [],
            },
        ]);

        if ($former !== null) {
            $this->webhooks()->dispatch($former, ['server' => WebhookDispatcher::server($server), ...$details]);
        }
    }

    /** @return array{?WebhookEvent, ?string} the event, and the name it had before {@see WebhookEvent} */
    private static function eventsFor(DeploymentType $type, bool $isDone): array
    {
        return match ($type) {
            DeploymentType::INSTALL, DeploymentType::REINSTALL, DeploymentType::IMPORT => $isDone
                ? [WebhookEvent::SERVER_READY, WebhookEvents::SERVER_INSTALLATION_COMPLETED]
                : [WebhookEvent::SERVER_INSTALL_FAILED, WebhookEvents::SERVER_INSTALLATION_FAILED],
            DeploymentType::MIGRATE => $isDone
                ? [WebhookEvent::SERVER_MOVED, WebhookEvents::SERVER_MIGRATION_COMPLETED]
                : [WebhookEvent::SERVER_MOVE_FAILED, WebhookEvents::SERVER_MIGRATION_FAILED],
            DeploymentType::RESTORE => [
                $isDone ? WebhookEvent::BACKUP_RESTORED : WebhookEvent::BACKUP_RESTORE_FAILED,
                null,
            ],
            // The server is gone with its deployments when a deletion works, and says so itself.
            DeploymentType::DELETE => [$isDone ? null : WebhookEvent::SERVER_DELETE_FAILED, null],
        };
    }

    private function webhooks(): WebhookDispatcher
    {
        return app(WebhookDispatcher::class);
    }
}
