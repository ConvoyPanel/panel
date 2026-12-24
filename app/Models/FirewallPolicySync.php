<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A node that doesn't have the latest version of a firewall policy yet.
 *
 * @property int $id
 * @property int $firewall_policy_id
 * @property int $node_id
 * @property ?string $error What Proxmox said. Null when the node didn't answer.
 * @property ?CarbonImmutable $failed_at Null while the first try is still to come.
 * @property-read FirewallPolicy $policy
 * @property-read Node $node
 */
class FirewallPolicySync extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['failed_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<FirewallPolicy, $this>
     */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(FirewallPolicy::class, 'firewall_policy_id');
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeFailed(Builder $query): void
    {
        $query->whereNotNull('failed_at');
    }
}
