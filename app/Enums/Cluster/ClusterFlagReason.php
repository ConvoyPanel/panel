<?php

namespace App\Enums\Cluster;

/**
 * Why a cluster row is flagged for a human. Stored as this key with a
 * properties bag (`clusters.flag_properties`), never as a sentence, so the
 * frontend owns the wording. See ClusterIdentityService.
 */
enum ClusterFlagReason: string
{
    /**
     * The reported members share nothing with the recorded ones. Properties:
     * `reported` and `recorded`, each a list of node names.
     */
    case DISJOINT_MEMBERS = 'disjoint_members';
}
