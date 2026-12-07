<?php

namespace Database\Seeders;

use App\Models\Node;
use App\Services\Anchor\AnchorEnrollmentService;
use Illuminate\Database\Seeder;

/**
 * Seed a single, real Proxmox node from environment variables, and print the
 * command that enrolls its agent.
 *
 * Intended for a disposable sandbox where an agent needs a live node to test
 * against — NOT for production. The panel reaches a node's Proxmox API only
 * through Anchor, so the node is usable once `anchor enroll` has run on the
 * host with the printed command and `systemctl start anchor` has started it.
 *
 *   PROXMOX_FQDN          host address, e.g. 10.0.0.10 or pve.example.com   (required)
 *   PROXMOX_VERIFY_TLS    verify the agent's TLS cert (default false)
 *   PROXMOX_NODE_NAME     PVE cluster node name for the API path              (default: fqdn's first label)
 *
 * Idempotent: if a node with the same fqdn already exists it is left as-is, so
 * re-running (e.g. after migrate:fresh) never creates duplicates.
 *
 * Run:  php artisan db:seed --class=DevNodeSeeder
 */
class DevNodeSeeder extends Seeder
{
    public function run(AnchorEnrollmentService $enrollment): void
    {
        $fqdn = env('PROXMOX_FQDN');

        if (! $fqdn) {
            $this->command->warn('DevNodeSeeder skipped: set PROXMOX_FQDN in .env first.');

            return;
        }

        if ($existing = Node::query()->where('fqdn', $fqdn)->first()) {
            $this->command->info("DevNodeSeeder: node for {$fqdn} already exists (#{$existing->id}).");

            return;
        }

        // `name` is the *PVE cluster node name* used verbatim in the API path
        // (`/nodes/{name}/...`), NOT a friendly label — get it wrong and every
        // node call fails with "hostname lookup '<name>' failed". It defaults to
        // the fqdn's first DNS label (correct for a single-host `pveX.example.com`);
        // override with PROXMOX_NODE_NAME when the PVE hostname differs.
        $nodeName = env('PROXMOX_NODE_NAME') ?: explode('.', $fqdn)[0];

        // Factory supplies sane resource defaults (cpu/memory/etc.); the agent
        // is the real one, enrolled below.
        $node = Node::factory()->withoutAgent()->create([
            'display_name' => 'Dev Proxmox',
            'name' => $nodeName,
            'fqdn' => $fqdn,
            'should_verify_tls' => filter_var(env('PROXMOX_VERIFY_TLS', false), FILTER_VALIDATE_BOOLEAN),
        ]);

        $this->command->info("DevNodeSeeder: created node #{$node->id} for {$fqdn}. Enroll its agent on the host:");
        $this->command->line($enrollment->issue($node)->command);
    }
}
