<?php

namespace App\Models;

use App\Enums\Server\MissedStartCause;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A server that ran before its node restarted, until it runs again.
 *
 * There is one for each of them as soon as the node is back. Most are gone within minutes, while
 * Proxmox starts them. The rest are settled once Proxmox is done, and those the dashboard lists.
 *
 * @property int $id
 * @property int $server_id
 * @property int $node_id
 * @property CarbonImmutable $restarted_at when the node booted
 * @property ?MissedStartCause $cause
 * @property ?string $error what Proxmox said
 * @property ?CarbonImmutable $settled_at when Proxmox was done starting servers and this one was off
 * @property Server $server
 * @property Node $node
 */
class MissedStart extends Model
{
    protected $guarded = ['id'];

    public static array $validationRules = [
        'server_id' => 'required|integer|exists:servers,id',
        'node_id' => 'required|integer|exists:nodes,id',
        'restarted_at' => 'required|date',
        'cause' => 'nullable|string',
        'error' => 'nullable|string',
        'settled_at' => 'nullable|date',
    ];

    protected function casts(): array
    {
        return [
            'restarted_at' => 'datetime',
            'cause' => MissedStartCause::class,
            'settled_at' => 'datetime',
        ];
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
}
