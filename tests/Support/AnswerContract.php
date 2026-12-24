<?php

namespace Tests\Support;

use App\Support\OpenApi\ErrorCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * What holds for every answer of the APIs. {@see TestCase} checks it for each request any
 * test makes, so a new endpoint can't answer in a shape of its own.
 */
final class AnswerContract
{
    /** Sign-in has answers of its own, Fortify's among them. The reference is an OpenAPI document. */
    private const OWN_SHAPE = ['api/auth/*', 'api/docs/*'];

    /** WebAuthn's own JSON, which the browser takes as it is. */
    private const WEBAUTHN = ['*/passkeys/registration-options', '*/passkeys/authentication-options'];

    /** What Laravel adds to an error in debug mode. */
    private const DEBUG = ['exception', 'file', 'line', 'trace', 'previous'];

    public static function check(Request $request, Response $response): void
    {
        if (! $response instanceof JsonResponse || ! $request->is('api/*') || $request->is('api/anchor/*', 'api/provisioning/*', 'api/\_\_*')) {
            return;
        }

        $answer = json_decode((string) $response->getContent(), true);
        $at = "{$request->method()} /{$request->path()} answered {$response->getStatusCode()}";

        if ($response->getStatusCode() >= 400) {
            self::checkError($answer, $response->getStatusCode(), $at);
        } elseif (is_array($answer) && $answer !== [] && ! $request->is(...self::OWN_SHAPE, ...self::WEBAUTHN)) {
            Assert::assertArrayHasKey('data', $answer, "{$at} without `data`.");
            Assert::assertSame([], array_values(array_diff(array_keys($answer), ['data', 'meta', 'pagination'])), "{$at} with something next to `data`.");
        }
    }

    private static function checkError(mixed $answer, int $status, string $at): void
    {
        Assert::assertIsArray($answer, "{$at} without a body.");
        Assert::assertIsString($answer['code'] ?? null, "{$at} without a `code`.");
        Assert::assertIsString($answer['message'] ?? null, "{$at} without a `message`.");
        Assert::assertSame([], array_values(array_diff(array_keys($answer), ['message', 'code', 'errors', 'details', ...self::DEBUG])), "{$at} with something else in the error.");

        $documented = [...ErrorCatalog::COMMON, ...ErrorCatalog::APPLICATION, ...ErrorCatalog::CLIENT][$answer['code']][0] ?? null;

        if ($documented !== null) {
            Assert::assertSame($documented, $status, "{$at} with the code {$answer['code']}, which ErrorCatalog has as {$documented}.");
        } else {
            Assert::assertContains($answer['code'], ErrorCatalog::PANEL_ONLY, "{$at} with a code ErrorCatalog doesn't have.");
        }
    }
}
