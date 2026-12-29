<?php

namespace App\Models;

use App\Enums\Network\AddressOrigin;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Network\AddressVersion;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
use Staudenmeir\EloquentHasManyDeep\HasOneDeep;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

/**
 * @property int $id
 * @property int $address_block_id
 * @property ?int $server_id
 * @property AddressState $state
 * @property ?AddressStateReason $state_reason
 * @property ?int $migration_deployment_id The migration it is reserved for.
 * @property ?string $note Why an operator reserved it.
 * @property AddressVersion $version
 * @property string $ip
 * @property int $prefix_length
 * @property ?string $gateway
 * @property ?string $mac_address
 * @property AddressOrigin $origin
 * @property ?CarbonImmutable $observed_at
 * @property AddressBlock $addressBlock
 * @property ?Server $server
 */
class Address extends Model
{
    use HasFactory, HasRelationships;

    public $timestamps = false;

    protected $guarded = ['id'];

    public static array $validationRules = [
        'address_block_id' => ['exists:address_blocks,id', 'required'],
        'server_id' => ['exists:servers,id', 'nullable'],
        'ip' => ['ip'],
        'prefix_length' => ['numeric', 'min:0', 'max:128', 'required'],
    ];

    public function casts(): array
    {
        return [
            'state' => AddressState::class,
            'state_reason' => AddressStateReason::class,
            'origin' => AddressOrigin::class,
            'observed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<AddressBlock, $this>
     */
    public function addressBlock(): BelongsTo
    {
        return $this->belongsTo(AddressBlock::class);
    }

    public function addressBlockGroup(): HasOneDeep
    {
        return $this->hasOneDeep(
            AddressBlockGroup::class,
            [AddressBlock::class],
            [
                'id',
                'id',
            ],
            [
                'address_block_id',
                'address_block_group_id',
            ]);
    }

    public function networkInterfaces(): HasManyDeep
    {
        return $this->hasManyDeep(
            NetworkInterface::class,
            [AddressBlock::class, AddressBlockGroup::class, 'address_block_group_to_network_interface'],
            [
                'id',
                'id',
                'address_block_group_id',
                'id',
            ],
            [
                'address_block_id',
                'address_block_group_id',
                'id',
                null,
            ]
        );
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** Reserved by the panel because allocating it would break the subnet; operators can't free it. */
    public function isSystemReserved(): bool
    {
        return $this->state === AddressState::Reserved
            && $this->state_reason === AddressStateReason::System;
    }

    /**
     * Hand back addresses a migration reserved and won't use. Scoped to the
     * migration reason, so it can't free one that has been assigned or that
     * something else reserved in the meantime.
     *
     * @param  array<int, int>  $ids
     */
    public static function releaseMigrationReservation(array $ids): int
    {
        return $ids === [] ? 0 : self::query()
            ->whereIn('id', $ids)
            ->where('state_reason', AddressStateReason::Migration)
            ->update([
                'server_id' => null,
                'state' => AddressState::Available,
                'state_reason' => null,
                'migration_deployment_id' => null,
            ]);
    }

    /**
     * Reserved for a migration that is over, or that no longer exists while
     * no other is running.
     */
    public function scopeLeakedByMigration(Builder $query): Builder
    {
        $running = Deployment::query()
            ->where('type', DeploymentType::MIGRATE)
            ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING]);

        return $query
            ->where('state_reason', AddressStateReason::Migration)
            // A row without a migration only matches while none is running:
            // in SQL, null isn't "not in" a list unless the list is empty.
            ->whereNotIn('migration_deployment_id', $running->select('id'));
    }

    public function scopeWithIPv4(Builder $query): Builder
    {
        return $query->whereHas('addressBlock', function (Builder $query): void {
            $query->where('version', AddressVersion::IPv4);
        });
    }

    public function scopeWithIPv6(Builder $query): Builder
    {
        return $query->whereHas('addressBlock', function (Builder $query): void {
            $query->where('version', AddressVersion::IPv6);
        });
    }

    public function getVersionAttribute(): AddressVersion
    {
        return $this->addressBlock->version;
    }

    public function getGatewayAttribute(): ?string
    {
        return $this->addressBlock->gateway;
    }

    public function getMacAddressAttribute(): ?string
    {
        return $this->addressBlock->mac_address;
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
