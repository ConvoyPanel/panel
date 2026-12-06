<?php

namespace App\Data\Server\Backup;

use App\Enums\Server\Backup\BackupFrequency;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Models\BackupPolicy;
use App\Models\Node;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * A backup policy as the admin list and its edit dialog see it.
 */
class BackupPolicyData extends Data
{
    /**
     * @param  list<int>  $weekdays
     * @param  list<array{id: int, name: string}>  $nodes  by display name
     */
    public function __construct(
        public string $uuid,
        public string $name,
        public BackupFrequency $frequency,
        #[LiteralTypeScriptType('number[]')]
        public array $weekdays,
        public ?int $dayOfMonth,
        public string $time,
        public int $keep,
        public BackupMode $mode,
        public BackupCompressionType $compressionType,
        public bool $appliesToAllNodes,
        #[LiteralTypeScriptType('{ id: number; name: string }[]')]
        public array $nodes,
        public bool $clientsCanChange,
        public bool $clientsCanDisable,
        public bool $isEnabled,
        public int $serverCount,
        public ?CarbonImmutable $nextRunAt,
        public ?BackupPolicyRunData $lastRun,
        public CarbonImmutable $createdAt,
    ) {}

    /**
     * Expects `nodes` loaded and, from the list query, `servers_in_scope_count`
     * and the last run's counts; falls back to querying for them one at a time.
     */
    public static function fromModel(BackupPolicy $policy): self
    {
        return new self(
            uuid: $policy->uuid,
            name: $policy->name,
            frequency: $policy->frequency,
            weekdays: $policy->weekdays ?? [],
            dayOfMonth: $policy->day_of_month,
            time: $policy->time,
            keep: $policy->keep,
            mode: $policy->mode,
            compressionType: $policy->compression_type,
            appliesToAllNodes: $policy->applies_to_all_nodes,
            nodes: $policy->applies_to_all_nodes ? [] : $policy->nodes
                ->sortBy('display_name')
                ->map(fn (Node $node) => ['id' => $node->id, 'name' => $node->display_name])
                ->values()
                ->all(),
            clientsCanChange: $policy->clients_can_change,
            clientsCanDisable: $policy->clients_can_disable,
            isEnabled: $policy->is_enabled,
            serverCount: (int) ($policy->getAttribute('servers_in_scope_count') ?? $policy->serversInScope()->count()),
            nextRunAt: $policy->is_enabled ? $policy->next_run_at : null,
            lastRun: BackupPolicyRunData::forPolicy($policy),
            createdAt: $policy->created_at,
        );
    }
}
