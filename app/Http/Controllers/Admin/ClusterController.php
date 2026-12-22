<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Controllers\Controller;
use App\Jobs\Node\EnableClusterFirewallJob;
use App\Models\Cluster;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ClusterController extends Controller
{
    /**
     * Clears the identity tripwire (see ClusterIdentityService) after the
     * operator has confirmed this row is the cluster now reporting in. While
     * the flag stands, storage adoption and server placement reconciliation
     * for the whole scope hold back, so this is the explicit resolution step.
     *
     * Confirming adopts the reported members as the recorded ones. Clearing
     * the flag alone would not last: the next poll would compare the same
     * disjoint sets and raise it again.
     */
    public function unflag(Cluster $cluster)
    {
        $reported = $cluster->flag_properties['reported'] ?? null;

        if (is_array($reported) && $reported !== []) {
            $cluster->forceFill(['member_names' => array_values($reported)]);
        }

        $cluster->clearFlag();
        $cluster->save();

        Audit::record(
            AuditEvent::ADMIN_CLUSTER_UNFLAGGED,
            subject: $cluster,
            properties: ['name' => $cluster->name],
        );

        return response()->noContent();
    }

    /**
     * Turns on Proxmox's datacenter firewall for this scope, which Convoy
     * never does by itself: it changes every member's firewall and every
     * server's policies (see ClusterFirewallService::enable()). Runs as a job,
     * and the node page shows it running and why it failed, if it does.
     */
    public function enableFirewall(Cluster $cluster)
    {
        if ($cluster->firewall_enforced === true) {
            throw new ConflictHttpException(__('The firewall is already on.'));
        }

        if ($cluster->firewall_enabling_at !== null && $cluster->firewall_enabling_at->gt(now()->subMinutes(10))) {
            throw new ConflictHttpException(__('The firewall is already being turned on.'));
        }

        $cluster->forceFill(['firewall_enabling_at' => now(), 'firewall_error' => null])->save();

        EnableClusterFirewallJob::dispatch($cluster->id);

        Audit::record(
            AuditEvent::ADMIN_CLUSTER_FIREWALL_APPROVED,
            subject: $cluster,
            properties: ['name' => $cluster->name, 'nodes' => $cluster->nodes()->pluck('display_name')->all()],
        );

        return response()->noContent();
    }
}
