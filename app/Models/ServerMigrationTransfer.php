<?php

namespace App\Models;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One guest's journey across the Anchor transport.
 *
 * Written before anything remote is asked for and filled in as each step
 * learns something the next one needs. The row exists so the rollback does not
 * have to reconstruct the attempt from a chain it was not part of: whatever is
 * set here is what has to be undone, and whatever is null never happened.
 *
 * @property int $id
 * @property int $deployment_id
 * @property int $server_id
 * @property int $source_node_id
 * @property int $destination_node_id
 * @property int $source_vmid
 * @property int $destination_vmid
 * @property string $destination_storage
 * @property ?MigrationDisposition $disposition null when an older version of the panel started it
 * @property ?int $destination_interface_id
 * @property ?string $export_job_id
 * @property ?string $install_job_id
 * @property ?string $artifact
 * @property ?string $sha256
 * @property ?int $size
 * @property int $export_attempts
 * @property int $install_attempts
 * @property ?CarbonImmutable $export_lost_at when Anchor last said it doesn't know the export
 * @property bool $was_running
 * @property bool $holds_onboot
 * @property ?CarbonImmutable $verified_at
 * @property ?CarbonImmutable $source_destroy_requested_at
 * @property ?CarbonImmutable $source_destroyed_at
 * @property ?CarbonImmutable $rolled_back_at
 * @property Deployment $deployment
 * @property Server $server
 * @property Node $sourceNode
 * @property Node $destinationNode
 * @property ?NetworkInterface $destinationInterface
 */
class ServerMigrationTransfer extends Model
{
    protected $guarded = ['id'];

    public static array $validationRules = [
        'deployment_id' => 'required|integer|exists:deployments,id',
        'server_id' => 'required|integer|exists:servers,id',
        'source_node_id' => 'required|integer|exists:nodes,id',
        'destination_node_id' => 'required|integer|exists:nodes,id',
        'source_vmid' => 'required|integer|min:100',
        'destination_vmid' => 'required|integer|min:100',
        'destination_storage' => 'required|string|max:191',
        'disposition' => 'nullable|string|max:191',
        'destination_interface_id' => 'nullable|integer|exists:network_interfaces,id',
        'export_job_id' => 'nullable|string|max:191',
        'install_job_id' => 'nullable|string|max:191',
        'artifact' => 'nullable|string|max:191',
        'sha256' => 'nullable|string|size:64',
        'size' => 'nullable|integer|min:0',
        'export_attempts' => 'sometimes|integer|min:0',
        'was_running' => 'sometimes|boolean',
        'holds_onboot' => 'sometimes|boolean',
        'export_lost_at' => 'nullable|date',
        'verified_at' => 'nullable|date',
        'source_destroy_requested_at' => 'nullable|date',
        'source_destroyed_at' => 'nullable|date',
        'rolled_back_at' => 'nullable|date',
    ];

    protected function casts(): array
    {
        return [
            'source_vmid' => 'integer',
            'destination_vmid' => 'integer',
            'disposition' => MigrationDisposition::class,
            'destination_interface_id' => 'integer',
            'size' => 'integer',
            'export_attempts' => 'integer',
            'install_attempts' => 'integer',
            'export_lost_at' => 'datetime',
            'was_running' => 'boolean',
            'holds_onboot' => 'boolean',
            'verified_at' => 'datetime',
            'source_destroy_requested_at' => 'datetime',
            'source_destroyed_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    /**
     * Transfers whose server isn't on the destination yet and may still get
     * there, so the destination VMID is spoken for. Also when only the switch
     * failed, which can be tried again: not one from before that could be, and
     * not an earlier one of a server that has moved since.
     *
     * @param  Builder<ServerMigrationTransfer>  $query
     */
    public function scopeUnfinished(Builder $query): void
    {
        $query->whereNull('rolled_back_at')->where(fn (Builder $transfer) => $transfer
            ->whereHas('deployment', fn (Builder $deployment) => $deployment
                ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING]))
            ->orWhere(fn (Builder $failed) => $failed
                ->whereNotNull('source_destroy_requested_at')
                ->whereNotNull('disposition')
                ->whereHas('deployment', fn (Builder $deployment) => $deployment->where('status', DeploymentStatus::FAILED))
                ->whereHas('server', fn (Builder $server) => $server
                    ->where('lifecycle', ServerLifecycle::MIGRATION_FAILED)
                    ->whereColumn('servers.node_id', 'server_migration_transfers.source_node_id')
                    ->whereColumn('servers.vmid', 'server_migration_transfers.source_vmid'))));
    }

    /** How many dumps this transfer is allowed before it gives up. */
    public const MAX_EXPORT_ATTEMPTS = 2;

    /** The same for the restore, which an Anchor that restarts loses. */
    public const MAX_INSTALL_ATTEMPTS = 2;

    /**
     * Whether the destination guest has been checked and found good. The
     * source guest may not be destroyed without this.
     */
    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /**
     * Whether the source guest is known to be gone. Not the point of no
     * return; {@see isPastPointOfNoReturn()} is.
     */
    public function isCommitted(): bool
    {
        return $this->source_destroyed_at !== null;
    }

    /**
     * The point of no return: the panel has asked the source node to delete
     * its copy. The request may have arrived even when no answer came back,
     * so from here the source copy may be gone and the verified copy on the
     * destination may be the only one. A rollback would delete it. Past this
     * point a migration only goes forward.
     */
    public function isPastPointOfNoReturn(): bool
    {
        return $this->source_destroy_requested_at !== null || $this->isCommitted();
    }

    /** What the step that deletes the source copy ends with when nobody saw the copy go. */
    public function unconfirmedDelete(): string
    {
        $node = $this->sourceNode->name;

        return sprintf("Couldn't confirm that %s deleted VMID %d. If it's still on %s, delete it there.", $node, $this->source_vmid, $node);
    }

    /**
     * Flag the server for an admin: the panel couldn't confirm that the
     * source node deleted its copy. The flag clears itself once the source
     * node answers a poll without that VMID.
     */
    public function flagSourceForReview(bool $isRunning = false): void
    {
        $this->server->raiseFlag(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED, [
            'node' => $this->sourceNode->name,
            'node_id' => $this->source_node_id,
            'vmid' => $this->source_vmid,
            ...($isRunning ? ['is_running' => true] : []),
        ]);
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function sourceNode(): BelongsTo
    {
        return $this->belongsTo(Node::class, 'source_node_id');
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function destinationNode(): BelongsTo
    {
        return $this->belongsTo(Node::class, 'destination_node_id');
    }

    /**
     * @return BelongsTo<NetworkInterface, $this>
     */
    public function destinationInterface(): BelongsTo
    {
        return $this->belongsTo(NetworkInterface::class, 'destination_interface_id');
    }
}
