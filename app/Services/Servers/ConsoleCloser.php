<?php

namespace App\Services\Servers;

use App\Jobs\Node\CloseConsolesJob;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Support\Anchor\AnchorConsoleProtocol;

/**
 * Closes open consoles when the access behind them ends. Queued, because the node may be away and
 * signing somebody out can't wait for it. An Anchor too old for this keeps a console open for up
 * to 12 hours.
 */
class ConsoleCloser
{
    /** The consoles opened from one sign-in. */
    public function forSession(string $sessionId): void
    {
        $this->everywhere(['session' => AnchorConsoleProtocol::sessionClaim($sessionId)]);
    }

    /** Every console a person has open. */
    public function forUser(User $user): void
    {
        $this->everywhere(['subject' => $user->uuid]);
    }

    /** Every console on a server, or only one person's. */
    public function forServer(Server $server, ?User $user = null): void
    {
        // Only on its own node: another one can have a VM with the same VMID.
        if ($server->node->anchorCan(AnchorConsoleProtocol::CLOSE_CAPABILITY)) {
            $this->dispatch($server->node, [
                ...($user === null ? [] : ['subject' => $user->uuid]),
                'vm_id' => $server->vmid,
            ]);
        }
    }

    /** @param  array{subject?: string, session?: string}  $selector */
    private function everywhere(array $selector): void
    {
        Node::query()
            ->whereJsonContains('agent_capabilities', AnchorConsoleProtocol::CLOSE_CAPABILITY)
            ->get()
            ->each(fn (Node $node) => $this->dispatch($node, $selector));
    }

    /** @param  array{subject?: string, session?: string, vm_id?: int}  $selector */
    private function dispatch(Node $node, array $selector): void
    {
        CloseConsolesJob::dispatch($node->id, $selector, microtime(true))->afterCommit();
    }
}
