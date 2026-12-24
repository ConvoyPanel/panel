<?php

namespace App\Models;

use App\Models\Concerns\CountsAddressStates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

/**
 * @property int $id
 * @property string $name
 * @property ?string $description
 * @property ?int $nat_network_id
 * @property ?array<array-key, string> $nameservers For servers whose first address comes from this pool.
 * @property ?NetworkInterface $natNetwork
 * @property Collection<int, AddressBlock> $addressBlocks
 */
class AddressBlockGroup extends Model
{
    use CountsAddressStates, HasFactory, HasRelationships;

    public $timestamps = false;

    protected $guarded = ['id'];

    public static array $validationRules = [
        'name' => 'required|string|max:40',
        'description' => 'nullable|string|max:191',
        // What a server whose first address comes from this pool resolves with.
        'nameservers' => 'sometimes|nullable|array|max:3',
        'nameservers.*' => 'ip',
    ];

    protected function casts(): array
    {
        return [
            'nameservers' => 'array',
        ];
    }

    /**
     * Gets the nodes that this address block group is connected to via network interfaces.
     */
    public function nodes(): HasManyDeep
    {
        return $this->hasManyDeep(
            Node::class,
            ['address_block_group_to_network_interface', NetworkInterface::class],
            [
                'address_block_group_id', // Foreign key on the pivot table
                'id',                     // Foreign key on the network_interfaces table
                'id',                      // Local key on the nodes table
            ],
            [
                'id',                     // Local key on the address_block_groups table
                'network_interface_id',   // Foreign key on the pivot table
                'node_id',                 // Foreign key on the network_interfaces table
            ]
        );
    }

    /**
     * @return HasMany<AddressBlock, $this>
     */
    public function addressBlocks(): HasMany
    {
        return $this->hasMany(AddressBlock::class);
    }

    /**
     * Every address under the pool, through its blocks.
     *
     * Only used for counting: it lets a page of pools carry its capacity in the same query as the
     * rows, rather than one round trip per pool to add up its blocks.
     *
     * @return HasManyThrough<Address, AddressBlock, $this>
     */
    public function addresses(): HasManyThrough
    {
        return $this->hasManyThrough(
            Address::class,
            AddressBlock::class,
            'address_block_group_id',
            'address_block_id',
            'id',
            'id',
        );
    }

    /**
     * Gets the network interfaces this address block group is allocated to.
     *
     * @return BelongsToMany<NetworkInterface, $this>
     */
    public function networkInterfaces(): BelongsToMany
    {
        return $this->belongsToMany(
            NetworkInterface::class,
            'address_block_group_to_network_interface',
            'address_block_group_id',
            'network_interface_id'
        )->withPivot('vlan_tag');
    }

    /** What a NAT network's pool says about its blocks when one would change. */
    public static function natBlocksFixed(): string
    {
        return __('Its block is the network’s range in Proxmox and can’t change.');
    }

    /**
     * The NAT network this pool was made for, if any. Its one block is the
     * network's subnet in Proxmox, so the pool stays attached to that network
     * alone and its blocks don't change.
     *
     * @return BelongsTo<NetworkInterface, $this>
     */
    public function natNetwork(): BelongsTo
    {
        return $this->belongsTo(NetworkInterface::class, 'nat_network_id');
    }

    public function belongsToNatNetwork(): bool
    {
        return $this->nat_network_id !== null;
    }

    /**
     * Why a change can't be made to this pool, or null when it isn't a NAT
     * network's. $then is the sentence that follows: what happens instead.
     */
    public function natPoolRefusal(string $then): ?string
    {
        if (! $this->belongsToNatNetwork()) {
            return null;
        }

        /** @var NetworkInterface $network */
        $network = $this->natNetwork()->with('node')->firstOrFail();

        return __('This pool belongs to the NAT network :network on :node. :then', ['network' => $network->name, 'node' => $network->node->name, 'then' => $then]);
    }

    /**
     * @param  string  $field  the request field the message is filed under
     *
     * @throws ValidationException when this is a NAT network's pool
     */
    public function refuseIfNatPool(string $field, string $then): void
    {
        $message = $this->natPoolRefusal($then);

        if ($message !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /**
     * The column Laravel should look at for route model binding.
     */
    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
