<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Services\Auth\StaffSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * Ends "Sign in as": out of the customer's account and back into one's own. Where that takes a
 * sign-in, nobody is signed in after it.
 */
class ReturnToOwnAccountController
{
    public function __invoke(Request $request, StaffSession $staffSession): Response
    {
        $account = $request->user();

        // The customer's own session has nowhere to go back to, and stays.
        if ($staffSession->staff($account) === null) {
            return response()->noContent();
        }

        $staff = $staffSession->returnTo($account);

        Audit::record(AuditEvent::AUTH_LOGOUT, subject: $account);

        // Not logout(), which ends "remember me" on the customer's own devices too.
        Auth::logoutCurrentDevice();
        $request->session()->invalidate();

        if ($staff !== null) {
            Auth::login($staff);
        }

        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
