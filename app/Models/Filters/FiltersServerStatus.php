<?php

namespace App\Models\Filters;

use App\Enums\Server\ServerLifecycle;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;

/** @extends FiltersOneOf<Server> */
class FiltersServerStatus extends FiltersOneOf
{
    public function __construct()
    {
        parent::__construct(
            ['ready', 'waiting', 'installing', 'migrating', 'restoring', 'deleting', 'failed', 'flagged', 'suspended'],
            fn (Builder $query, string $status) => match ($status) {
                'failed' => $query->whereIn('lifecycle', ServerLifecycle::failed()),
                'flagged' => $query->whereNotNull('flagged_at'),
                'suspended' => $query->whereNotNull('suspended_at'),
                'ready' => $query->where('lifecycle', ServerLifecycle::READY)->whereNull('suspended_at'),
                'waiting' => $query->where('lifecycle', ServerLifecycle::DEFERRED_OS_SELECTION),
                'restoring' => $query->where('lifecycle', ServerLifecycle::RESTORING_BACKUP),
                'installing', 'deleting' => $query->where('lifecycle', $status),
                'migrating' => $query->where('lifecycle', $status)->orWhereHas('queuedMigration'),
            },
        );
    }
}
