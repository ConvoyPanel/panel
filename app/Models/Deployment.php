<?php

namespace App\Models;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Node\PollNodeStatusJob;
use App\Jobs\Server\ReadGuestStateJob;
use App\Jobs\Server\StartQueuedMigrationsJob;
use App\Services\Nodes\GuestStateCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $server_id
 * @property ?int $image_definition_id
 * @property ?int $image_version_id
 * @property DeploymentType $type
 * @property DeploymentStatus $status
 * @property bool $should_start_on_completion
 * @property ?array<string, mixed> $context What its jobs have to remember between them.
 * @property Server $server
 * @property ?ImageDefinition $imageDefinition
 * @property ?ImageVersion $imageVersion
 */
class Deployment extends Model
{
    const UPDATED_AT = null;

    const CREATED_AT = null;

    /**
     * Fields that are not mass assignable.
     *
     * @var list<string>
     */
    protected $guarded = [
        'id',
    ];

    /**
     * Rules ensuring that the raw data stored in the database meets expectations.
     */
    public static array $validationRules = [
        'server_id' => 'required|exists:servers,id',
        'image_definition_id' => 'nullable|exists:image_definitions,id',
        'image_version_id' => 'nullable|exists:image_versions,id',
        'type' => 'required|string|in:install,reinstall,delete,import,migrate,restore',
        'status' => 'required|string|in:pending,running,completed,failed',
        'should_start_on_completion' => 'required|boolean',
        'requested_at' => 'required|date',
        'started_at' => 'nullable|date',
        'completed_at' => 'nullable|date',
    ];

    public function casts(): array
    {
        return [
            'type' => DeploymentType::class,
            'status' => DeploymentStatus::class,
            'should_start_on_completion' => 'boolean',
            'context' => 'array',
            'requested_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * What was chosen. Kept beside the version so a deployment still says which
     * image an operator picked even after that image is rebuilt or retired.
     *
     * @return BelongsTo<ImageDefinition, $this>
     */
    public function imageDefinition(): BelongsTo
    {
        return $this->belongsTo(ImageDefinition::class);
    }

    /**
     * What was actually built. The disks and hashes this server came from.
     *
     * @return BelongsTo<ImageVersion, $this>
     */
    public function imageVersion(): BelongsTo
    {
        return $this->belongsTo(ImageVersion::class);
    }

    /**
     * @return HasMany<DeploymentStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(DeploymentStep::class)
            ->orderBy('sequence')
            ->orderBy('id');
    }

    /**
     * Create steps, stamping each with the next sequence number so their display
     * order is explicit and stays correct even when steps are added by more than
     * one action (a reinstall appends build steps after delete steps).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return Collection<int, DeploymentStep>
     */
    public function addSteps(array $rows): Collection
    {
        $rows = array_values($rows);
        $next = (int) $this->steps()->max('sequence');

        foreach ($rows as $i => $row) {
            $rows[$i]['sequence'] = $next + $i + 1;
        }

        return $this->steps()->createMany($rows);
    }

    public function begin(): void
    {
        $this->update([
            'status' => DeploymentStatus::RUNNING,
            'started_at' => now(),
        ]);
    }

    /** Finished, and the server is ready. */
    public function complete(): void
    {
        $this->end(DeploymentStatus::COMPLETED, ServerLifecycle::READY);

        if ($this->status !== DeploymentStatus::COMPLETED) {
            return;
        }

        // The last step started the guest, or an install or a restore left it off. Without this a
        // list says "Unknown", or what the old guest was, until the node is polled again.
        $state = match (true) {
            $this->should_start_on_completion && ! $this->server->isSuspended() && ! $this->isStillToStart() => PowerState::RUNNING,
            in_array($this->type, [DeploymentType::INSTALL, DeploymentType::REINSTALL, DeploymentType::RESTORE], true) => PowerState::STOPPED,
            default => null,
        };

        if ($state !== null) {
            app(GuestStateCache::class)->observe($this->server, $state);
        }

        // After a move nothing of the kind is known, and a restored guest may not have started. One
        // that is starting is read when it has (see SendPowerCommandJob): now it would still be off.
        if ($this->type === DeploymentType::MIGRATE
            || ($this->type === DeploymentType::RESTORE && $state !== PowerState::RUNNING)) {
            ReadGuestStateJob::afterCommand($this->server, null);
        }

        // Its VM was gone, and now it has one again. Only the poll says so, and Proxmox lists a new
        // VM a few seconds late.
        if ($this->server->flag_reason === ServerFlagReason::GUEST_MISSING) {
            PollNodeStatusJob::dispatch($this->server->node_id)->delay(now()->addSeconds(10));
        }
    }

    /** Whether Proxmox never took the start. A restore is complete all the same. */
    private function isStillToStart(): bool
    {
        return $this->steps()->where('name', 'start-vm')->where('status', '!=', DeploymentStatus::COMPLETED)->exists();
    }

    /** Failed. Without a lifecycle, the server gets the one that follows from how far it got. */
    public function fail(?ServerLifecycle $lifecycle = null): void
    {
        // A job of a canceled rebuild that was still running. Its server may be rebuilding again.
        if ($this->isCancelRequested() && $this->status->isTerminal()) {
            return;
        }

        $this->end(DeploymentStatus::FAILED, $lifecycle ?? $this->lifecycleOnFailure());
    }

    /**
     * What the server is once this deployment has failed. A rebuild downloads the image before it
     * touches the guest, so until it starts deleting that, the server is what it was before.
     */
    public function lifecycleOnFailure(): ServerLifecycle
    {
        return match ($this->type) {
            DeploymentType::DELETE => ServerLifecycle::DELETION_FAILED,
            DeploymentType::MIGRATE => ServerLifecycle::MIGRATION_FAILED,
            DeploymentType::RESTORE => ($this->context['after_failed_install'] ?? false)
                ? ServerLifecycle::INSTALL_FAILED
                : ServerLifecycle::READY,
            DeploymentType::REINSTALL => $this->hasStartedDeletingGuest()
                ? ServerLifecycle::INSTALL_FAILED
                : ServerLifecycle::READY,
            DeploymentType::INSTALL, DeploymentType::IMPORT => ServerLifecycle::INSTALL_FAILED,
        };
    }

    private function hasStartedDeletingGuest(): bool
    {
        // Queued before rebuilds downloaded the image first, a rebuild has the steps in the old
        // order, and the same holds for it.
        return $this->steps()
            ->where('name', 'delete-vm')
            ->where('status', '!=', DeploymentStatus::PENDING)
            ->exists();
    }

    /**
     * The status and the server lifecycle it implies are one fact in two rows, so they are
     * committed together. The server goes first: what listens for the deployment, such as a
     * webhook, reports the server too.
     */
    private function end(DeploymentStatus $status, ServerLifecycle $lifecycle): void
    {
        DB::transaction(function () use ($status, $lifecycle): void {
            $current = Server::query()->lockForUpdate()->find($this->server_id)?->lifecycle;

            // The server is the deletion's by now, and stays that when the deletion failed.
            if ($this->type !== DeploymentType::DELETE && $current?->isBeingDeleted()) {
                $this->abandon();

                return;
            }

            $this->server->update(['lifecycle' => $lifecycle]);

            $this->update([
                'status' => $status,
                'completed_at' => now(),
            ]);
        });

        // Its place in the queue is free.
        if ($this->type === DeploymentType::MIGRATE && QueuedMigration::query()->exists()) {
            StartQueuedMigrationsJob::dispatch();
        }
    }

    /** Over because the server is being deleted. That isn't a failure anybody is told about. */
    public function abandon(): void
    {
        if ($this->status->isTerminal()) {
            return;
        }

        $this->updateQuietly([
            'status' => DeploymentStatus::FAILED,
            'completed_at' => now(),
        ]);
    }

    /** Somebody canceled the migration or the rebuild, and its chain is to end. */
    public function isCancelRequested(): bool
    {
        return (bool) ($this->context['cancel_requested'] ?? false);
    }

    public function scopeNonCompleted(Builder $query): void
    {
        $query->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING]);
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
