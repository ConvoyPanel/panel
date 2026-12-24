<?php

namespace App\Http\Controllers\Client;

use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;

/** What the account page shows of the authenticator app. Fortify turns it on and off. */
class AuthenticatorController
{
    public function status(Request $request)
    {
        return ['data' => [
            // Fortify's answer rather than whether there's a secret: one alone is an abandoned
            // setup. It leaves out passkeys, which the account's second-factor check counts.
            'enabled' => $request->user()->hasEnabledTwoFactorAuthentication(),
        ]];
    }

    public function qrCode(Request $request)
    {
        abort_if($request->user()->two_factor_secret === null, 404);

        return ['data' => [
            'svg' => $request->user()->twoFactorQrCodeSvg(),
            'url' => $request->user()->twoFactorQrCodeUrl(),
        ]];
    }

    public function secretKey(Request $request)
    {
        abort_if($request->user()->two_factor_secret === null, 404);

        return ['data' => [
            'secret_key' => Fortify::currentEncrypter()->decrypt($request->user()->two_factor_secret),
        ]];
    }
}
