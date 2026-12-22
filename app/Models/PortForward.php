<?php

namespace App\Models;

use App\Enums\Network\PortForwardProtocol;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A public port on the server's node forwarded to a port on the server's
 * private address.
 *
 * @property int $id
 * @property int $server_id
 * @property PortForwardProtocol $protocol
 * @property int $public_port
 * @property int $private_port
 * @property ?string $description
 * @property ?string $refused_reason Why the node's agent left it out. Null while it is in place.
 * @property Server $server
 */
class PortForward extends Model
{
    use HasFactory;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    public static array $validationRules = [
        'server_id' => 'required|integer|exists:servers,id',
        'protocol' => 'required|string|in:tcp,udp,both',
        'public_port' => 'required|integer|min:1|max:65535',
        'private_port' => 'required|integer|min:1|max:65535',
        'description' => 'nullable|string|max:191',
    ];

    protected function casts(): array
    {
        return [
            'protocol' => PortForwardProtocol::class,
            'public_port' => 'integer',
            'private_port' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
