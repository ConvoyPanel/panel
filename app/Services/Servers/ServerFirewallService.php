<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\Config\NetworkDeviceData;
use App\Data\Server\Proxmox\Config\ServerConfigData;
use App\Data\Server\Proxmox\Firewall\FirewallLogEntryData;
use App\Data\Server\Proxmox\Firewall\FirewallMacroData;
use App\Data\Server\Proxmox\Firewall\FirewallOptionsData;
use App\Data\Server\Proxmox\Firewall\FirewallRefData;
use App\Data\Server\Proxmox\Firewall\FirewallRuleData;
use App\Data\Server\Proxmox\Network\IpsetData;
use App\Data\Server\Proxmox\Network\LockedIpData;
use App\Enums\Server\Firewall\FirewallLogLevel;
use App\Enums\Server\Firewall\FirewallPolicy;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\ConfigModifiedException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxFirewallClient;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ServerFirewallService
{
    public function __construct(
        private ProxmoxFirewallClient $firewallClient,
        private FirewallPolicyService $policies,
        private FirewallRulesetLock $lock,
    ) {}

    /**
     * Automatically configures the firewall options for IP address management.
     *
     * Deliberately limited to the two options the platform guarantees: the
     * firewall being on at all, and ipfilter, which is what makes the
     * per-interface anti-spoof ipsets below actually bind. The default
     * policies are NOT set here -- they belong to the user, who can change
     * them from the server's firewall page, and this method runs on every
     * network sync (address changes, rebuilds, VM syncs). Writing them here
     * would silently revert a user's default-deny posture the next time any
     * of those happened.
     *
     * @throws RequestException
     */
    public function configureFirewall(Server $server): void
    {
        $this->firewallClient->setServer($server)->updateOptions([
            'enable' => true,
            'ipfilter' => true,
        ]);
    }

    /**
     * Writes the inbound and outbound policies a server's firewall page shows
     * when it has none: ACCEPT. Proxmox's own default inbound policy for a
     * guest is DROP, so a guest left without one loses all inbound traffic the
     * moment the datacenter firewall is turned on.
     *
     * Only missing policies are written, so a policy the user chose stays.
     *
     * @throws RequestException
     */
    public function seedDefaultPolicies(Server $server): void
    {
        $this->firewallClient->setServer($server);

        $options = $this->firewallClient->getConfiguredOptions();
        $payload = [];

        foreach (['policy_in', 'policy_out'] as $key) {
            if (blank($options[$key] ?? null)) {
                $payload[$key] = FirewallPolicy::Accept->value;
            }
        }

        if ($payload !== []) {
            $this->firewallClient->updateOptions($payload);
        }
    }

    /**
     * Whether Proxmox filters the guest's traffic: its firewall is on, and so is the one on
     * `net0`. Whether the cluster's is on doesn't count, because that can change any time.
     *
     * @throws RequestException
     */
    public function isFiltering(Server $server, ServerConfigData $config): bool
    {
        $options = $this->firewallClient->setServer($server)->getConfiguredOptions();
        $net0 = $config->networkDevices->firstWhere('id', 0);

        return (int) ($options['enable'] ?? 0) === 1
            && $net0 instanceof NetworkDeviceData
            && $net0->isFirewallEnabled === true;
    }

    /**
     * Whether turning the guest's firewall on puts something into effect that somebody left in it:
     * a rule, or a policy that drops traffic.
     *
     * @throws RequestException
     */
    public function hasDormantRules(Server $server, ServerConfigData $config): bool
    {
        if ($this->isFiltering($server, $config)) {
            return false;
        }

        $options = $this->firewallClient->getConfiguredOptions();

        foreach (['policy_in', 'policy_out'] as $key) {
            if (filled($options[$key] ?? null) && $options[$key] !== FirewallPolicy::Accept->value) {
                return true;
            }
        }

        return collect($this->firewallClient->getRawRules())
            ->contains(fn (array $rule) => (int) ($rule['enable'] ?? 0) === 1);
    }

    /**
     * @return Collection<int, FirewallRuleData>
     *
     * @throws RequestException
     */
    public function getRules(Server $server): Collection
    {
        return $this->firewallClient->setServer($server)->getRules();
    }

    /**
     * Puts a rule into the ruleset at $position, or at the end.
     *
     * Proxmox ignores `pos` on create and always inserts at the top of the
     * ruleset -- verified against the live API, where a create sent with
     * `pos: 1` still landed at index 0 and pushed the existing rule down.
     *
     * The first matching rule wins, so at the top it would override every rule
     * and firewall policy already in the list. It is therefore created switched
     * off and marked, moved to its place, and only then switched on. One that
     * doesn't get that far is removed, here or by the next change or sync.
     *
     * @throws RequestException
     */
    public function createRule(Server $server, FirewallRuleData $rule, ?int $position = null): void
    {
        $this->change($server, function (array $rules) use ($rule, $position): void {
            // Never above the firewall policies: a rule there would be matched
            // before them and could undo them.
            $position = min(
                max($position ?? count($rules), FirewallPolicyService::firstClientPosition($rules)),
                count($rules),
            );
            $payload = $rule->toPayload();

            if ($position === 0) {
                $this->reportRefusedFields(fn () => $this->firewallClient->createRule($payload));

                return;
            }

            $this->reportRefusedFields(fn () => $this->firewallClient->createRule([
                ...$payload,
                'enable' => 0,
                'comment' => FirewallPolicyService::UNFINISHED,
            ]));

            try {
                $this->firewallClient->moveRule(0, $this->toInsertIndex(0, $position));
                $this->firewallClient->updateRule($position, isset($payload['comment'])
                    ? $payload
                    : [...$payload, 'delete' => 'comment']);
            } catch (Throwable $e) {
                $this->removeUnfinishedRules();

                throw $e;
            }
        });
    }

    /**
     * Makes one change to the ruleset, with no other running for the server.
     * $change gets the rules as they are.
     *
     * A ruleset with rules above a policy is put right first when the change
     * doesn't name a position the caller read, and afterwards when it does.
     *
     * @param  Closure(list<array<string, mixed>>): void  $change
     *
     * @throws RequestException
     */
    private function change(Server $server, Closure $change, bool $namesPosition = false): void
    {
        $this->lock->run($server, function () use ($server, $change, $namesPosition): void {
            $rules = $this->firewallClient->setServer($server)->getRawRules();
            $broken = FirewallPolicyService::needsRepair($rules);

            if ($broken && ! $namesPosition && $this->repair($server)) {
                $rules = $this->firewallClient->getRawRules();
            }

            $change($rules);

            if ($broken && $namesPosition) {
                $this->repair($server);
            }
        });
    }

    /** A failure is only logged: the change stays below the policies without it. */
    private function repair(Server $server): bool
    {
        try {
            $this->policies->pin($server);

            return true;
        } catch (RequestException|ConnectionException $e) {
            Log::warning("Couldn't put the firewall policies back at the top of server {$server->id}", ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function removeUnfinishedRules(): void
    {
        try {
            foreach (array_reverse($this->firewallClient->getRawRules()) as $rule) {
                if (FirewallPolicyService::isUnfinished($rule)) {
                    $this->firewallClient->deleteRule((int) $rule['pos']);
                }
            }
        } catch (RequestException|ConnectionException) {
            // It's switched off, and the next change or sync removes it.
        }
    }

    /**
     * Translates "the index this rule should end up at" into the index Proxmox
     * actually wants.
     *
     * `moveto` names the slot to insert *before* in the list as it stands
     * right now, so a rule traveling downwards has to account for its own
     * removal shifting everything above it up by one. Verified live: moving
     * index 0 to `moveto: 2` in a three-rule set leaves the rule at index 1.
     */
    private function toInsertIndex(int $from, int $to): int
    {
        return $to > $from ? $to + 1 : $to;
    }

    /**
     * Replaces the rule at $position.
     *
     * Fields the caller dropped are named in the request's `delete` list --
     * omitting them would leave the old value in place, and sending them empty
     * does not clear them either.
     *
     * @throws RequestException
     */
    public function updateRule(
        Server $server,
        int $position,
        FirewallRuleData $rule,
        ?string $digest = null,
    ): void {
        $this->change($server, function (array $rules) use ($position, $rule, $digest): void {
            $existing = $this->findRule($rules, $position);
            $payload = $rule->toPayload();
            $cleared = $rule->clearedKeysAgainst($existing);

            if ($cleared !== []) {
                $payload['delete'] = implode(',', $cleared);
            }

            if ($digest !== null) {
                $payload['digest'] = $digest;
            }

            $this->guardAgainstStaleWrite(
                fn () => $this->reportRefusedFields(fn () => $this->firewallClient->updateRule($position, $payload)),
                $digest,
            );
        }, namesPosition: true);
    }

    /**
     * Proxmox decides which protocols, ports, macros, aliases and IP sets a rule can name, so a
     * value it doesn't know is only found out here. Its answer goes on the field it's about.
     *
     * @throws RequestException
     * @throws ValidationException
     */
    private function reportRefusedFields(callable $write): void
    {
        try {
            $write();
        } catch (RequestException $e) {
            $properties = array_flip(FirewallRuleData::OPTIONAL_KEYS);
            $messages = [];

            foreach ($e->parameterErrors() as $parameter => $error) {
                $field = isset($properties[$parameter]) ? Str::snake($properties[$parameter]) : $parameter;
                $messages[$field] = __("Proxmox didn't accept this value: :error.", ['error' => $error]);
            }

            throw $messages === [] ? $e : ValidationException::withMessages($messages);
        }
    }

    /**
     * @throws RequestException
     */
    public function moveRule(
        Server $server,
        int $position,
        int $newPosition,
        ?string $digest = null,
    ): void {
        $this->change($server, function (array $rules) use ($position, $newPosition, $digest): void {
            // Proves the rule exists before asking Proxmox to move it, so a stale
            // index fails as a 404 rather than silently reordering something else.
            $this->findRule($rules, $position);

            // As with a new rule, nothing moves above the firewall policies.
            $newPosition = max($newPosition, FirewallPolicyService::firstClientPosition($rules));

            $this->guardAgainstStaleWrite(
                fn () => $this->firewallClient->moveRule(
                    $position,
                    $this->toInsertIndex($position, $newPosition),
                    $digest,
                ),
                $digest,
            );
        }, namesPosition: true);
    }

    /**
     * @throws RequestException
     */
    public function deleteRule(Server $server, int $position, ?string $digest = null): void
    {
        $this->change($server, function (array $rules) use ($position, $digest): void {
            $this->findRule($rules, $position);

            $this->guardAgainstStaleWrite(
                fn () => $this->firewallClient->deleteRule($position, $digest),
                $digest,
            );
        }, namesPosition: true);
    }

    /**
     * @throws RequestException
     */
    public function getOptions(Server $server): FirewallOptionsData
    {
        $options = $this->firewallClient->setServer($server)->getOptions();

        // Whether anything on this page applies at all: Proxmox enforces guest
        // firewalls only while the datacenter firewall is on.
        $options->isEnforced = $server->node->cluster?->firewall_enforced;

        return $options;
    }

    /**
     * Applies the options a user is allowed to change.
     *
     * `enable` and `ipfilter` are deliberately absent: {@see configureFirewall}
     * rewrites both on every network sync, so accepting them here would offer
     * a control that silently reverts.
     *
     * @throws RequestException
     */
    public function updateOptions(
        Server $server,
        FirewallPolicy $inboundPolicy,
        FirewallPolicy $outboundPolicy,
        FirewallLogLevel $inboundLogLevel,
        FirewallLogLevel $outboundLogLevel,
        ?string $digest = null,
    ): FirewallOptionsData {
        $payload = [
            'policy_in' => $inboundPolicy->value,
            'policy_out' => $outboundPolicy->value,
            'log_level_in' => $inboundLogLevel->value,
            'log_level_out' => $outboundLogLevel->value,
        ];

        if ($digest !== null) {
            $payload['digest'] = $digest;
        }

        $this->firewallClient->setServer($server);

        $this->guardAgainstStaleWrite(
            fn () => $this->firewallClient->updateOptions($payload),
            $digest,
        );

        return $this->getOptions($server);
    }

    /**
     * Runs a write, translating Proxmox's digest refusal into a 409 the client
     * can act on. Only meaningful when a digest was actually sent.
     *
     * @throws ConfigModifiedException
     * @throws RequestException
     */
    private function guardAgainstStaleWrite(callable $write, ?string $digest): void
    {
        try {
            $write();
        } catch (RequestException $e) {
            if ($digest !== null && $this->isConfigModifiedError($e)) {
                throw new ConfigModifiedException;
            }

            throw $e;
        }
    }

    /**
     * Whether Proxmox rejected the write because the digest no longer matched.
     * Same wording as {@see ProxmoxConfigClient}.
     */
    private function isConfigModifiedError(RequestException $e): bool
    {
        return Str::contains(
            Str::lower($e->getMessage()),
            ['changed by other user', 'modified configuration'],
        );
    }

    /**
     * @return Collection<int, FirewallRefData>
     *
     * @throws RequestException
     */
    public function getRefs(Server $server): Collection
    {
        return $this->firewallClient->setServer($server)->getRefs();
    }

    /**
     * @return Collection<int, FirewallLogEntryData>
     *
     * @throws RequestException
     */
    public function getLog(Server $server, int $start = 0, int $limit = 100): Collection
    {
        return $this->firewallClient
            ->setServer($server)
            ->getLog($start, $limit)
            // Proxmox returns a single `{"n":1,"t":"no content"}` line rather
            // than an empty list when there is nothing to show. Passing that
            // through would render the literal words as a log entry.
            ->reject(fn (FirewallLogEntryData $entry) => trim($entry->raw) === ''
                || strtolower(trim($entry->raw)) === 'no content')
            ->values();
    }

    /**
     * The cluster's macro list, cached because it only changes with a Proxmox
     * upgrade and every rule form asks for it.
     *
     * @return Collection<int, FirewallMacroData>
     *
     * @throws RequestException
     */
    public function getMacros(Server $server): Collection
    {
        return Cache::remember(
            "nodes.{$server->node_id}.firewall.macros",
            now()->addHour(),
            fn () => $this->firewallClient->setServer($server)->getMacros(),
        );
    }

    /**
     * The client's rule at a position. A `GROUP` row isn't theirs, so it counts as missing.
     *
     * @param  list<array<string, mixed>>  $rules
     */
    private function findRule(array $rules, int $position): FirewallRuleData
    {
        $rule = collect($rules)->first(fn (array $rule) => (int) ($rule['pos'] ?? -1) === $position
            && ProxmoxFirewallClient::isClientRule($rule));

        if ($rule === null) {
            throw RefusedException::notFound('firewall_rule_not_found', __('Firewall rule not found'));
        }

        return FirewallRuleData::fromRaw($rule);
    }

    /**
     * Deletes an IP set and unlocks all IP addresses associated with it.
     *
     * @throws RequestException
     */
    public function deleteIpset(Server $server, string|IpsetData $ipset): void
    {
        $this->firewallClient->setServer($server);

        $this
            ->firewallClient
            ->getLockedIps($ipset)
            ->each(function (LockedIpData $lockedIp) use ($ipset): void {
                $this->firewallClient->unlockIp($ipset, $lockedIp);
            });

        $this->firewallClient->deleteIpset($ipset);
    }

    /**
     * Clears all IP sets and unlocks all IP addresses associated with them.
     *
     * @throws RequestException
     */
    public function clearIpsets(Server $server): void
    {
        $this->firewallClient->setServer($server);

        $this
            ->firewallClient
            ->getIpsets()
            ->each(function (IpsetData $ipset) use ($server): void {
                $this->deleteIpset($server, $ipset);
            });
    }

    /**
     * Locks the specified IP addresses in the given IP set.
     *
     * @throws RequestException
     */
    public function lockIps(Server $server, array $addresses, string|IpsetData $ipset): void
    {
        if ($ipset instanceof IpsetData) {
            $ipset = $ipset->name;
        }

        $this->firewallClient->setServer($server);

        $this->firewallClient->createIpset($ipset);

        foreach ($addresses as $address) {
            $this->firewallClient->lockIp($ipset, $address);
        }
    }
}
