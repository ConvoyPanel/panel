<?php

namespace App\Data\Server\Backup;

use App\Enums\Server\Backup\BackupFrequency;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Models\BackupPolicy;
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
     * @param  list<string>  $nodeTags  empty unless it covers tagged nodes
     * @param  list<string>  $serverTags  empty unless it covers tagged servers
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
        #[LiteralTypeScriptType('string[]')]
        public array $nodeTags,
        #[LiteralTypeScriptType('string[]')]
        public array $serverTags,
        public bool $clientsCanChange,
        public bool $clientsCanDisable,
        public bool $isEnabled,
        public int $serverCount,
        public ?CarbonImmutable $nextRunAt,
        public ?BackupPolicyRunData $lastRun,
        public CarbonImmutable $createdAt,
    ) {}

    /**
     * Takes `servers_in_scope_count` and the last run's counts from the list
     * query when it has them, and otherwise queries for them one at a time.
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
            nodeTags: $policy->applies_to_all_nodes ? [] : $policy->node_tags,
            serverTags: $policy->applies_to_all_nodes ? [] : $policy->server_tags,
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
