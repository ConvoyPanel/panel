<?php

namespace App\Models;

use App\Enums\Server\VmidScopeType;
use Illuminate\Database\Eloquent\Model as EloquentModel;

/**
 * Where VMIDs are handed out from for one cluster, or one standalone node.
 *
 * @property int $id
 * @property VmidScopeType $scope_type
 * @property int $scope_id
 * @property ?int $next_vmid The lowest VMID the panel will hand out next. Only goes up.
 * @property ?int $range_start The lowest VMID the panel hands out, when set.
 * @property ?int $range_end The highest VMID the panel hands out, when set.
 */
class VmidScope extends EloquentModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scope_type' => VmidScopeType::class,
        ];
    }
}
