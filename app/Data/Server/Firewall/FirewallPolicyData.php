<?php

namespace App\Data\Server\Firewall;

use App\Models\FirewallPolicy;
use App\Models\FirewallPolicySync;
use App\Models\Server;
use App\Support\OpenApi\Unwrapped;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * A firewall policy as the admin list and its edit dialog see it.
 */
class FirewallPolicyData extends Data
{
    /**
     * @param  list<string>  $nodeTags  empty unless it covers tagged nodes
     * @param  list<string>  $serverTags  empty unless it covers tagged servers
     * @param  DataCollection<int, FirewallPolicyRuleData>  $rules
     * @param  DataCollection<int, FirewallPolicyServerData>  $exemptServers
     * @param  DataCollection<int, UnappliedNodeData>  $unappliedNodes  nodes that couldn't be given the latest change
     */
    public function __construct(
        public string $uuid,
        public string $name,
        public bool $appliesToAllNodes,
        #[LiteralTypeScriptType('string[]')]
        public array $nodeTags,
        #[LiteralTypeScriptType('string[]')]
        public array $serverTags,
        #[DataCollectionOf(FirewallPolicyRuleData::class)]
        #[Unwrapped]
        public DataCollection $rules,
        public bool $clientsCanDisable,
        public ?string $clientNote,
        public bool $isEnabled,
        public int $serverCount,
        #[DataCollectionOf(FirewallPolicyServerData::class)]
        #[Unwrapped]
        public DataCollection $exemptServers,
        public int $turnedOffCount,
        #[DataCollectionOf(UnappliedNodeData::class)]
        #[Unwrapped]
        public DataCollection $unappliedNodes,
        public CarbonImmutable $createdAt,
    ) {}

    public static function fromModel(FirewallPolicy $policy): self
    {
        $exempt = $policy->exemptServers()->orderBy('name')->get();

        return new self(
            uuid: $policy->uuid,
            name: $policy->name,
            appliesToAllNodes: $policy->applies_to_all_nodes,
            nodeTags: $policy->applies_to_all_nodes ? [] : $policy->node_tags,
            serverTags: $policy->applies_to_all_nodes ? [] : $policy->server_tags,
            rules: FirewallPolicyRuleData::collect(
                array_map(fn (array $rule) => FirewallPolicyRuleData::fromRule($rule), $policy->rules),
                DataCollection::class,
            )->withoutWrapping(),
            clientsCanDisable: $policy->clients_can_disable,
            clientNote: $policy->client_note,
            isEnabled: $policy->is_enabled,
            serverCount: $policy->serversInScope()->count(),
            exemptServers: FirewallPolicyServerData::collect(
                $exempt->map(fn (Server $server) => FirewallPolicyServerData::fromModel($server))->all(),
                DataCollection::class,
            )->withoutWrapping(),
            turnedOffCount: $policy->clients_can_disable
                ? $policy->servers()->wherePivot('is_turned_off', true)->wherePivot('is_exempt', false)->count()
                : 0,
            unappliedNodes: UnappliedNodeData::collect(
                $policy->syncs()->failed()->with('node')->get()
                    ->map(fn (FirewallPolicySync $sync) => UnappliedNodeData::fromModel($sync))
                    ->sortBy('name')
                    ->values()
                    ->all(),
                DataCollection::class,
            )->withoutWrapping(),
            createdAt: $policy->created_at,
        );
    }
}
