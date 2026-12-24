<?php

namespace App\Support\Api;

use App\Models\PersonalAccessToken;
use Illuminate\Http\Request;

final class TokenRequest
{
    /** Whether a program sent this with an API token, rather than the panel with a session. */
    public static function is(Request $request): bool
    {
        $user = $request->user();

        return $user !== null
            && method_exists($user, 'currentAccessToken')
            && $user->currentAccessToken() instanceof PersonalAccessToken;
    }
}
