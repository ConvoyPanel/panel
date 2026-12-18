<?php

namespace App\Http\Controllers\Anchor;

use App\Http\Middleware\SignAnchorResponse;
use App\Services\Anchor\PanelIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The panel's identity document: its key, a pending rotation, and the
 * certificates the key vouches for.
 *
 * Anchor fetches it over a connection that accepts any certificate, before it
 * enrolls and whenever the panel shows a certificate it doesn't know, and
 * trusts nothing in it until the signature checks out against its pin.
 */
class IdentityController
{
    public function __invoke(Request $request, PanelIdentity $identity): JsonResponse
    {
        return response()->json($identity->document(SignAnchorResponse::signer($request)));
    }
}
