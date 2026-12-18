<?php

namespace App\Models;

use App\Enums\Cluster\ClusterFlagReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A storage scope: a PVE cluster, or a standalone node's private scope.
 *
 * Identified by the cluster CA's fingerprint, never by name -- see the
 * `create_clusters_table` migration for why. A null fingerprint means this is
 * the singleton scope of one standalone node; such a scope is keyed by being
 * referenced from that node's `cluster_id`, deliberately not by certificate
 * (a node separated from a cluster without a reinstall still carries the old
 * cluster's CA).
 *
 * @property int $id
 * @property ?string $fingerprint
 * @property ?string $name
 * @property ?array<int, string> $member_names
 * @property ?CarbonImmutable $flagged_at
 * @property ?ClusterFlagReason $flag_reason
 * @property ?array<string, mixed> $flag_properties
 * @property ?bool $firewall_enforced
 * @property ?CarbonImmutable $firewall_checked_at
 * @property ?CarbonImmutable $firewall_enabling_at
 * @property ?string $firewall_error
 */
class Cluster extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'member_names' => 'array',
            'flagged_at' => 'immutable_datetime',
            'flag_reason' => ClusterFlagReason::class,
            'flag_properties' => 'array',
            'firewall_enforced' => 'boolean',
            'firewall_checked_at' => 'immutable_datetime',
            'firewall_enabling_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<Node, $this>
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(Node::class);
    }

    /**
     * @return HasMany<Storage, $this>
     */
    public function storages(): HasMany
    {
        return $this->hasMany(Storage::class);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function raiseFlag(ClusterFlagReason $reason, array $properties): void
    {
        if ($this->flag_reason === $reason) {
            if ($this->flag_properties !== $properties) {
                $this->forceFill(['flag_properties' => $properties])->save();
            }

            return;
        }

        $this->forceFill([
            'flagged_at' => now(),
            'flag_reason' => $reason,
            'flag_properties' => $properties,
        ])->save();
    }

    public function clearFlag(): void
    {
        if ($this->flagged_at === null && $this->flag_reason === null) {
            return;
        }

        $this->forceFill(['flagged_at' => null, 'flag_reason' => null, 'flag_properties' => null])->save();
    }

    public function isStandalone(): bool
    {
        return $this->fingerprint === null;
    }

    /**
     * The column Laravel should look at for route model binding. The base
     * model says `uuid`, which clusters do not have.
     */
    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
