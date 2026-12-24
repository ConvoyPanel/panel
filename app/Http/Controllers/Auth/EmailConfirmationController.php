<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Services\Users\EmailChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The link sent to an account's new address. The service records
 * {@see AuditEvent::ACCOUNT_PROFILE_UPDATED}.
 */
class EmailConfirmationController
{
    /** @response array{data: array{email: string}} */
    public function __invoke(Request $request, EmailChangeService $changes, string $token): JsonResponse
    {
        $email = $changes->confirm($token, $request->ip())
            ?? throw RefusedException::notFound(
                'email_confirmation_invalid',
                __("This link doesn't work any more. Change the email on your profile again to get a new one."),
            );

        return response()->json(['data' => ['email' => $email]]);
    }
}
