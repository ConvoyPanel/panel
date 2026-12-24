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

    public function boot(): void
    {
        Server::created(fn (Server $server) => $this->webhooks()->notify(WebhookEvent::SERVER_CREATED, $server));
        Server::deleted(fn (Server $server) => $this->webhooks()->notify(WebhookEvent::SERVER_DELETED, $server, [
            // Its months are gone with it.
            'bandwidth' => [...BandwidthUsageData::current($server)->toArray(), 'to' => now()->toAtomString()],
        ]));

        Server::updated(function (Server $server) {
            $changed = array_values(array_intersect(self::SERVER_SETTINGS, $server->getChangedAttributeNames()));

            if ($changed !== []) {
                $this->webhooks()->notify(WebhookEvent::SERVER_UPDATED, $server, ['changed' => ServerLimitsData::namesOf($changed)]);
            }
        });

        Deployment::updated(function (Deployment $deployment) {
            if ($deployment->wasChanged('status') && $deployment->status->isTerminal()) {
                $this->deploymentEnded($deployment);
            }
        });

        Backup::updated(function (Backup $backup) {
            // A backup is finished once, when completed_at is first set; error_code says how.
            if (! $backup->wasChanged('completed_at') || $backup->getOriginal('completed_at') !== null) {
                return;
            }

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
        });
    }

    private function deploymentEnded(Deployment $deployment): void
    {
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
        $failedStep = $isDone ? null : $deployment->steps()->where('status', DeploymentStatus::FAILED)->first();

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
                DeploymentType::RESTORE => ['backup' => self::restoredBackup($deployment)],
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

    /**
     * Which backup was restored, without the panel's own ID of it.
     *
     * @return ?array{uuid: ?string, name: ?string}
     */
    private static function restoredBackup(Deployment $deployment): ?array
    {
        // The update that ends a restore can clear the context too.
        $backup = $deployment->getOriginal('context')['backup'] ?? null;

        return $backup === null ? null : ['uuid' => $backup['uuid'] ?? null, 'name' => $backup['name'] ?? null];
    }

    private function webhooks(): WebhookDispatcher
    {
        return app(WebhookDispatcher::class);
    }
}
