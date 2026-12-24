<?php

namespace App\Support\Api;

use App\Exceptions\HasErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives an error that has no `code` of its own the one of its status.
 *
 * An exception with a reason a client might handle names it with {@see HasErrorCode}.
 * The panel's pages show only the message of those, so a code added here has to be in
 * `GENERIC_CODES` in `resources/scripts/utils/http.ts`, too.
 */
class ErrorCode
{
    /** Read by Anchor and by guests being installed. Their answers are their own. */
    private const MACHINES = ['api/anchor/*', 'api/provisioning/*'];

    public const BY_STATUS = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        413 => 'body_too_large',
        419 => 'csrf_token_mismatch',
        422 => 'validation_failed',
        429 => 'too_many_requests',
        500 => 'server_error',
        503 => 'unavailable',
    ];

    public static function complete(Response $response, Request $request): Response
    {
        if (! $response instanceof JsonResponse
            || $response->getStatusCode() < 400
            || ! $request->is('api/*')
            || $request->is(...self::MACHINES)) {
            return $response;
        }

        $answer = $response->getData(true);

        if (! is_array($answer) || isset($answer['code'])) {
            return $response;
        }

        return $response->setData([
            ...Arr::only($answer, 'message'),
            'code' => self::BY_STATUS[$response->getStatusCode()]
                ?? self::BY_STATUS[$response->isServerError() ? 500 : 400],
            ...Arr::except($answer, 'message'),
        ]);
    }
}
