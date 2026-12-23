<?php

namespace Database\Factories;

use App\Models\FirewallPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FirewallPolicy>
 */
class FirewallPolicyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Block outbound mail',
            'applies_to_all_nodes' => true,
            'node_tags' => [],
            'server_tags' => [],
            'rules' => [
                ['direction' => 'out', 'action' => 'DROP', 'enabled' => true, 'protocol' => 'tcp', 'destination_port' => '25,465,587'],
            ],
            'clients_can_disable' => false,
            'client_note' => null,
            'is_enabled' => true,
        ];
    }

    /**
     * Limited to the nodes carrying every one of these tags.
     *
     * @param  list<string>  $tags
     */
    public function forTags(array $tags): static
    {
        return $this->state(['applies_to_all_nodes' => false, 'node_tags' => $tags]);
    }

    /**
     * Limited to the servers carrying every one of these tags.
     *
     * @param  list<string>  $tags
     */
    public function forServerTags(array $tags): static
    {
        return $this->state(['applies_to_all_nodes' => false, 'server_tags' => $tags]);
    }
}
