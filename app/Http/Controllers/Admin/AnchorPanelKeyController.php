<?php

namespace App\Http\Controllers\Admin;

use App\Data\Anchor\PanelKeyData;
use App\Services\Anchor\PanelIdentity;
use App\Services\Anchor\PanelKeyInstallations;
use App\Services\Anchor\VouchedCertificates;

/**
 * The panel's identity key and which installations have pinned it. Changing
 * the key is `convoy panel-key` on the panel's host, not something a browser
 * session can do.
 */
class AnchorPanelKeyController
{
    public function show(
        PanelIdentity $identity,
        PanelKeyInstallations $installations,
        VouchedCertificates $certificates,
    ): PanelKeyData {
        return PanelKeyData::fromIdentity($identity, $installations, $certificates);
    }
}
