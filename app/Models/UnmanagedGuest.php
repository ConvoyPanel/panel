<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A VM on a node that the panel has no server for.
 *
 * @property int $id
 * @property int $node_id
 * @property int $vmid
 * @property ?string $name
 * @property list<string> $addresses static ones from its cloud-init settings, without the prefix length
 * @property ?CarbonImmutable $scanned_at when its settings were last read
 * @property Node $node
 */
class UnmanagedGuest extends Model
{
    protected $guarded = ['id'];

    public static array $validationRules = [
        'node_id' => 'required|integer|exists:nodes,id',
        'vmid' => 'required|integer|min:100',
        'name' => 'nullable|string|max:191',
        'addresses' => 'present|array',
        'addresses.*' => 'ip',
        'scanned_at' => 'nullable|date',
    ];

    protected function casts(): array
    {
        return [
            'vmid' => 'integer',
            'addresses' => 'array',
            'scanned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Node, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /** Why a server can't be given $address, which this VM uses. */
    public function addressRefusal(Address $address): string
    {
        return __(":ip is used by VM :vmid on :node, which isn't in Convoy. Import that VM, or choose another address.", [
            'ip' => $address->ip,
            'vmid' => $this->vmid,
            'node' => $this->node->display_name,
        ]);
    }
}
