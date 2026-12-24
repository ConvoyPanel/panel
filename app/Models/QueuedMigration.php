<?php

namespace App\Models;

use App\Services\Servers\MigrationQueueService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A server that waits for its turn to move to another node, or is moving there.
 * See {@see MigrationQueueService}.
 *
 * @property int $id
 * @property string $batch Shared by the servers that move one after another.
 * @property int $server_id
 * @property int $node_id Where it goes.
 * @property ?int $storage_id
 * @property ?int $network_interface_id
 * @property bool $acknowledges_address_change
 * @property ?int $requested_by
 * @property ?int $deployment_id Set once it's moving.
 * @property CarbonImmutable $created_at
 * @property Server $server
 * @property Node $node
 * @property ?User $requester
 * @property ?Deployment $deployment
 */
class QueuedMigration extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['acknowledges_address_change' => 'boolean'];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Node, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<Deployment, $this> */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('deployment_id');
    }
}
