<?php

namespace Database\Factories;

use App\Support\Anchor\AnchorProtocol;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class NodeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'display_name' => $this->faker->words(2, true),
            'name' => $this->faker->word(),
            'should_verify_tls' => true,
            'fqdn' => $this->faker->domainName(),
            'socket_count' => 2,
            'core_count' => 16,
            'cpu_count' => 32,
            'memory' => 68719476736, // 64 gb
            'memory_overallocate' => 0,
            // An enrolled, healthy agent, which is the only way the panel
            // reaches a node's Proxmox API.
            'agent_uuid' => (string) Str::uuid(),
            'agent_secret' => Str::random(64),
            'agent_public_url' => 'https://'.$this->faker->domainName(),
            'agent_enrolled_at' => now(),
            'agent_last_seen_at' => now(),
            'agent_version' => '0.1.0-alpha.1',
            'agent_protocol_min' => AnchorProtocol::VERSION,
            'agent_protocol_max' => AnchorProtocol::VERSION,
            'agent_capabilities' => self::AGENT_CAPABILITIES,
        ];
    }

    /** What the default agent says it can do. */
    public const AGENT_CAPABILITIES = [
        'console.qemu.vnc',
        'console.qemu.terminal',
        AnchorProtocol::PVE_PROXY_CAPABILITY,
    ];

    /**
     * A node whose host is running an enrolled, healthy agent. The default;
     * kept so a test can say so where it matters.
     */
    public function withAgent(): static
    {
        return $this;
    }

    /** A node with no agent, as one carried over from v4 or v5 starts out. */
    public function withoutAgent(): static
    {
        return $this->state(fn (): array => [
            'agent_uuid' => null,
            'agent_secret' => null,
            'agent_public_url' => null,
            'agent_enrolled_at' => null,
            'agent_last_seen_at' => null,
            'agent_version' => null,
            'agent_protocol_min' => null,
            'agent_protocol_max' => null,
            'agent_capabilities' => null,
        ]);
    }
}
