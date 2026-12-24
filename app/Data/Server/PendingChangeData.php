<?php

namespace App\Data\Server;

use App\Enums\Server\PendingChange;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * A setting that counts once the server restarts.
 */
class PendingChangeData extends Data
{
    public function __construct(
        public PendingChange $change,
        public CarbonImmutable $changedAt,
    ) {}

    /** @return DataCollection<array-key, static> */
    public static function forServer(Server $server): DataCollection
    {
        $changes = array_map(fn (array $entry) => new self(
            change: PendingChange::from($entry['change']),
            changedAt: CarbonImmutable::parse($entry['changed_at']),
        ), $server->pending_changes ?? []);

        return self::collect($changes, DataCollection::class)->withoutWrapping();
    }
}
