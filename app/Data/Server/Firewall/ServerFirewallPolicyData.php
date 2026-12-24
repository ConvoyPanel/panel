<?php

namespace App\Data\Server\Firewall;

use App\Models\FirewallPolicy;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * A firewall policy as one server's firewall page shows it: its rules, sitting
 * above the server's own, and whether the client may turn it off there.
 */
class ServerFirewallPolicyData extends Data
{
    /**
     * @param  DataCollection<int, FirewallPolicyRuleData>  $rules
     */
    public function __construct(
        public string $uuid,
        public string $name,
        public ?string $note,
        #[DataCollectionOf(FirewallPolicyRuleData::class)]
        #[Unwrapped]
        public DataCollection $rules,
        public bool $canTurnOff,
        public bool $isOn,
    ) {}

    public static function fromModel(FirewallPolicy $policy, bool $isOn): self
    {
        return new self(
            uuid: $policy->uuid,
            name: $policy->name,
            note: $policy->client_note,
            rules: FirewallPolicyRuleData::collect(
                array_map(fn (array $rule) => FirewallPolicyRuleData::fromRule($rule), $policy->rules),
                DataCollection::class,
            )->withoutWrapping(),
            canTurnOff: $policy->clients_can_disable,
            isOn: $isOn,
        );
    }
}
