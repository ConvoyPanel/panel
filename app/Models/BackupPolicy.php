<?php

namespace App\Models;

use App\Enums\Server\Backup\BackupFrequency;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Models\Concerns\HasBackupCadence;
use App\Support\Backups\EffectiveBackupPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A recurring backup an admin set for every server on every node, or on the
 * nodes carrying every one of its tags.
 *
 * A panel-wide policy and a tagged one both run on a server they cover: they
 * stack rather than one shadowing the other, the same way two schedules on one
 * server would. Whether a client may change the timing or turn it off on their
 * own server is the admin's call, and is checked again every time it runs, so
 * taking a permission back takes effect on the next run.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property BackupFrequency $frequency
 * @property ?list<int> $weekdays
 * @property ?int $day_of_month
 * @property string $time
 * @property int $keep
 * @property BackupMode $mode
 * @property BackupCompressionType $compression_type
 * @property bool $applies_to_all_nodes
 * @property list<string> $node_tags
 * @property bool $clients_can_change
 * @property bool $clients_can_disable
 * @property bool $is_enabled
 * @property ?CarbonImmutable $next_run_at
 * @property ?CarbonImmutable $last_run_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property Collection<int, BackupPolicyOverride> $overrides
 */
class BackupPolicy extends Model
{
    use HasBackupCadence, HasFactory;

    protected $guarded = ['id', 'uuid', 'created_at', 'updated_at'];

    /** Mirror the column defaults, so a row made in this request already has them. */
    protected $attributes = [
        'applies_to_all_nodes' => true,
        'node_tags' => '[]',
        'clients_can_change' => false,
        'clients_can_disable' => false,
        'is_enabled' => true,
    ];

    public static array $validationRules = [
        'name' => ['required', 'string', 'min:1', 'max:40'],
        'keep' => ['required', 'integer', 'min:1', 'max:1000'],
        'mode' => ['required', 'string', 'in:snapshot,suspend,kill'],
        'compression_type' => ['required', 'string', 'in:none,lzo,gzip,zstd'],
        'applies_to_all_nodes' => ['sometimes', 'boolean'],
        'node_tags' => ['sometimes', 'array'],
        'clients_can_change' => ['sometimes', 'boolean'],
        'clients_can_disable' => ['sometimes', 'boolean'],
        'is_enabled' => ['sometimes', 'boolean'],
        'next_run_at' => ['nullable', 'date'],
        'last_run_at' => ['nullable', 'date'],
    ];

    public static function getRules(): array
    {
        return [...parent::getRules(), ...static::cadenceRules()];
    }

    protected function casts(): array
    {
        return [
            ...static::cadenceCasts(),
            'keep' => 'integer',
            'mode' => BackupMode::class,
            'compression_type' => BackupCompressionType::class,
            'applies_to_all_nodes' => 'boolean',
            'node_tags' => 'array',
            'clients_can_change' => 'boolean',
            'clients_can_disable' => 'boolean',
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $policy) {
            $policy->uuid ??= (string) Str::uuid();
        });
    }

    /**
     * @return HasMany<BackupPolicyOverride, $this>
     */
    public function overrides(): HasMany
    {
        return $this->hasMany(BackupPolicyOverride::class);
    }

    /**
     * @return HasMany<Backup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    /**
     * Policies that cover a node: every panel-wide one, and the tagged ones
     * whose every tag the node carries.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCoveringNode(Builder $query, Node $node): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('applies_to_all_nodes', true)
            ->orWhere(fn (Builder $query) => $query
                ->whereRaw('jsonb_array_length(node_tags) > 0')
                ->whereRaw('node_tags <@ ?::jsonb', [json_encode($node->tags ?? [])])));
    }

    /**
     * The servers this policy backs up, before any client turned it off.
     *
     * @return Builder<Server>
     */
    public function serversInScope(): Builder
    {
        $query = Server::query();

        if ($this->applies_to_all_nodes) {
            return $query;
        }

        // A policy with no tags left covers nothing, not everything.
        if ($this->node_tags === []) {
            return $query->whereRaw('false');
        }

        return $query->whereIn('node_id', Node::query()
            ->select('id')
            ->whereJsonContains('tags', $this->node_tags));
    }

    public function covers(Server $server): bool
    {
        if ($this->applies_to_all_nodes) {
            return true;
        }

        return $this->node_tags !== []
            && array_diff($this->node_tags, $server->node->tags ?? []) === [];
    }

    /**
     * What actually runs on one server: the policy, bent by the client's
     * override as far as the admin allows and no further.
     */
    public function effectiveFor(?BackupPolicyOverride $override): EffectiveBackupPolicy
    {
        $overrideCadence = $override?->cadence();
        $isChanged = $this->clients_can_change && $overrideCadence !== null;
        $isEnabled = ! ($this->clients_can_disable && $override !== null && ! $override->is_enabled);

        return new EffectiveBackupPolicy(
            policy: $this,
            override: $override,
            cadence: $isChanged ? $overrideCadence : $this->cadence(),
            keep: $isChanged && $override->keep !== null ? $override->keep : $this->keep,
            isChanged: $isChanged,
            isEnabled: $isEnabled,
            nextRunAt: match (true) {
                ! $this->is_enabled, ! $isEnabled => null,
                $isChanged => $override->next_run_at,
                default => $this->next_run_at,
            },
        );
    }
}
