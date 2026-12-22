<?php

namespace App\Http\Requests\Admin\FirewallPolicies;

use App\Enums\Server\Firewall\FirewallLogLevel;
use App\Enums\Server\Firewall\RuleAction;
use App\Enums\Server\Firewall\RuleDirection;
use App\Http\Requests\BaseApiRequest;
use App\Rules\NoBidiControls;
use App\Support\NodeTags;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

/**
 * Creating a policy takes all of it. Updating takes any part, so the switch on
 * a row can send `is_enabled` alone.
 *
 * Each rule takes the fields a server's own rule does, less `interface`: a
 * policy reaches servers whose network devices it knows nothing about.
 */
class FirewallPolicyRequest extends BaseApiRequest
{
    public const MAX_RULES = 50;

    /** Protocols an `icmp-type` may accompany, per Proxmox. */
    private const ICMP_PROTOCOLS = ['icmp', 'icmpv6', 'ipv6-icmp'];

    /** The rule fields, as the API and the `rules` column name them. */
    private const RULE_FIELDS = [
        'direction', 'action', 'enabled', 'macro', 'protocol', 'source_address', 'destination_address',
        'source_port', 'destination_port', 'icmp_type', 'log_level', 'comment',
    ];

    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $presence = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'min:1', 'max:40', new NoBidiControls],
            'applies_to_all_nodes' => [$presence, 'boolean'],
            'node_tags' => ['exclude_unless:applies_to_all_nodes,false,0', 'required', 'array', 'min:1', 'max:'.NodeTags::MAX_COUNT],
            'node_tags.*' => NodeTags::rules('node_tags')['node_tags.*'],
            'rules' => [$presence, 'array', 'min:1', 'max:'.self::MAX_RULES],
            'rules.*' => ['array:'.implode(',', self::RULE_FIELDS)],
            'rules.*.direction' => ['required', new Enum(RuleDirection::class)],
            'rules.*.action' => ['required', new Enum(RuleAction::class)],
            'rules.*.enabled' => ['sometimes', 'boolean'],
            'rules.*.macro' => ['nullable', 'string', 'max:128'],
            'rules.*.protocol' => ['nullable', 'string', 'max:32'],
            'rules.*.source_address' => ['nullable', 'string', 'max:512'],
            'rules.*.destination_address' => ['nullable', 'string', 'max:512'],
            'rules.*.source_port' => ['nullable', 'string', 'max:512'],
            'rules.*.destination_port' => ['nullable', 'string', 'max:512'],
            'rules.*.icmp_type' => ['nullable', 'string', 'max:64'],
            'rules.*.log_level' => ['nullable', new Enum(FirewallLogLevel::class)],
            'rules.*.comment' => ['nullable', 'string', 'max:255'],
            'clients_can_disable' => ['sometimes', 'boolean'],
            'client_note' => ['sometimes', 'nullable', 'string', 'max:255', new NoBidiControls],
            'is_enabled' => ['sometimes', 'boolean'],
            'exempt_servers' => ['sometimes', 'array', 'max:1000'],
            'exempt_servers.*' => ['uuid', 'distinct', 'exists:servers,uuid'],
        ];
    }

    /**
     * The checks that span two fields of one rule, the same ones a server's
     * own rule form makes.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                foreach ((array) $this->input('rules', []) as $index => $rule) {
                    if (! is_array($rule)) {
                        continue;
                    }

                    if (filled($rule['macro'] ?? null) && (filled($rule['protocol'] ?? null) || filled($rule['destination_port'] ?? null))) {
                        $validator->errors()->add("rules.{$index}.macro", __('A macro already sets the protocol and port.'));
                    }

                    if (filled($rule['icmp_type'] ?? null) && ! (is_string($rule['protocol'] ?? null) && in_array(strtolower($rule['protocol']), self::ICMP_PROTOCOLS, true))) {
                        $validator->errors()->add("rules.{$index}.icmp_type", __('An ICMP type needs the ICMP protocol.'));
                    }
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if ($this->has('node_tags')) {
            $this->merge(['node_tags' => NodeTags::normalize($this->input('node_tags'))]);
        }
    }

    /**
     * The policy columns this request sets. A panel-wide policy keeps no tags,
     * and a rule keeps only the fields it has a value for.
     *
     * @return array<string, mixed>
     */
    public function attributesForPolicy(): array
    {
        return [
            ...$this->safe()->only([
                'name',
                'applies_to_all_nodes',
                'clients_can_disable',
                'client_note',
                'is_enabled',
            ]),
            ...($this->has('applies_to_all_nodes') ? ['node_tags' => $this->validated('node_tags', [])] : []),
            ...($this->has('rules') ? ['rules' => array_map(
                fn (array $rule) => array_filter(
                    ['enabled' => true, ...$rule],
                    fn ($value) => $value !== null && $value !== '',
                ),
                $this->validated('rules'),
            )] : []),
        ];
    }
}
