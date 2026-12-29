<?php

namespace App\Models;

use App\Data\Server\Proxmox\Firewall\FirewallRuleData;
use App\Enums\Server\Firewall\FirewallLogLevel;
use App\Enums\Server\Firewall\RuleAction;
use App\Enums\Server\Firewall\RuleDirection;
use App\Models\Concerns\TargetsTags;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Firewall rules an admin puts above the client's own on every server it
 * covers.
 *
 * The rules are a Proxmox security group named {@see groupName()}, made in
 * each cluster the policy reaches. A covered server gets one `GROUP` rule
 * pointing at it, pinned at the top of its ruleset, and Proxmox stops at the
 * first rule that matches, so the policy wins over anything the client adds.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property bool $applies_to_all_nodes
 * @property list<string> $node_tags
 * @property list<string> $server_tags
 * @property list<array<string, mixed>> $rules
 * @property bool $clients_can_disable
 * @property ?string $client_note
 * @property bool $is_enabled
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class FirewallPolicy extends Model
{
    use HasFactory, TargetsTags;

    /** Every group Convoy makes starts with this, so its rows can be told from anyone else's. */
    public const GROUP_PREFIX = 'convoy-p';

    protected $guarded = ['id', 'uuid', 'created_at', 'updated_at'];

    /** Mirror the column defaults, so a row made in this request already has them. */
    protected $attributes = [
        'applies_to_all_nodes' => true,
        'node_tags' => '[]',
        'server_tags' => '[]',
        'rules' => '[]',
        'clients_can_disable' => false,
        'is_enabled' => true,
    ];

    public static array $validationRules = [
        'name' => ['required', 'string', 'min:1', 'max:40'],
        'applies_to_all_nodes' => ['sometimes', 'boolean'],
        'node_tags' => ['sometimes', 'array'],
        'server_tags' => ['sometimes', 'array'],
        'rules' => ['sometimes', 'array'],
        'clients_can_disable' => ['sometimes', 'boolean'],
        'client_note' => ['nullable', 'string', 'max:255'],
        'is_enabled' => ['sometimes', 'boolean'],
    ];

    protected function casts(): array
    {
        return [
            'applies_to_all_nodes' => 'boolean',
            'node_tags' => 'array',
            'server_tags' => 'array',
            'rules' => 'array',
            'clients_can_disable' => 'boolean',
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $policy) {
            $policy->uuid ??= (string) Str::uuid();
        });
    }

    /**
     * The servers with an exception for this policy.
     *
     * @return BelongsToMany<Server, $this>
     */
    public function servers(): BelongsToMany
    {
        return $this->belongsToMany(Server::class, 'firewall_policy_server')
            ->withPivot(['is_exempt', 'is_turned_off'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Server, $this>
     */
    public function exemptServers(): BelongsToMany
    {
        return $this->servers()->wherePivot('is_exempt', true);
    }

    /**
     * The nodes that don't have the latest version yet.
     *
     * @return HasMany<FirewallPolicySync, $this>
     */
    public function syncs(): HasMany
    {
        return $this->hasMany(FirewallPolicySync::class);
    }

    /**
     * The Proxmox security group holding the rules. Proxmox caps group names
     * at 18 characters, which a name made from the policy's name could pass.
     */
    public function groupName(): string
    {
        return self::groupNameFor($this->id);
    }

    public static function groupNameFor(int $id): string
    {
        return self::GROUP_PREFIX.$id;
    }

    public static function isGroupName(?string $name): bool
    {
        return $name !== null && preg_match('/^'.preg_quote(self::GROUP_PREFIX, '/').'\d+$/', $name) === 1;
    }

    /**
     * The policies a server should carry, in the order their `GROUP` rules go
     * at the top of its ruleset: policies aimed at tagged servers, then at
     * tagged nodes, then panel-wide ones, so the narrower one wins where two
     * match the same traffic.
     *
     * @return Builder<self>
     */
    public static function appliedTo(Server $server): Builder
    {
        return self::query()
            ->where('is_enabled', true)
            ->coveringServer($server)
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('firewall_policy_server')
                ->whereColumn('firewall_policy_server.firewall_policy_id', 'firewall_policies.id')
                ->where('firewall_policy_server.server_id', $server->id)
                ->where(fn ($query) => $query
                    ->where('firewall_policy_server.is_exempt', true)
                    ->orWhere(fn ($query) => $query
                        ->where('firewall_policy_server.is_turned_off', true)
                        ->where('firewall_policies.clients_can_disable', true))))
            ->narrowestFirst();
    }

    /**
     * The policy's rules as Proxmox rules, in order.
     *
     * @return list<FirewallRuleData>
     */
    public function ruleData(): array
    {
        return array_map(fn (array $rule): FirewallRuleData => self::toRuleData($rule), $this->rules);
    }

    /**
     * @param  array<string, mixed>  $rule  one entry of `rules`
     */
    public static function toRuleData(array $rule): FirewallRuleData
    {
        $text = fn (string $key): ?string => isset($rule[$key]) && $rule[$key] !== '' ? (string) $rule[$key] : null;

        return new FirewallRuleData(
            position: null,
            direction: RuleDirection::from($rule['direction']),
            action: RuleAction::from($rule['action']),
            isEnabled: (bool) ($rule['enabled'] ?? true),
            macro: $text('macro'),
            protocol: $text('protocol'),
            sourceAddress: $text('source_address'),
            destinationAddress: $text('destination_address'),
            sourcePort: $text('source_port'),
            destinationPort: $text('destination_port'),
            icmpType: $text('icmp_type'),
            interface: null,
            logLevel: ($level = $text('log_level')) ? FirewallLogLevel::from($level) : null,
            comment: $text('comment'),
            digest: null,
        );
    }
}
