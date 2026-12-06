<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Controllers\Controller;
use App\Models\Cluster;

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
}
