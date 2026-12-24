<?php

namespace Tests\Support;

use App\Support\OpenApi\ErrorCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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

    /**
     * Answers with names that aren't the API's: WebAuthn's, OpenAPI's, Proxmox's, and the
     * telemetry report's, which counts by route and by image.
     */
    private const FOREIGN_NAMES = ['*passkey*options', 'api/docs/*', 'api/*/images/schema', 'api/*/telemetry/report'];

    /** What Laravel adds to an error in debug mode. */
    private const DEBUG = ['exception', 'file', 'line', 'trace', 'previous'];

    public static function check(Request $request, Response $response): void
    {
        if (! $response instanceof JsonResponse || ! $request->is('api/*') || $request->is('api/anchor/*', 'api/provisioning/*', 'api/\_\_*')) {
            return;
        }

        $answer = json_decode((string) $response->getContent(), true);
        $at = "{$request->method()} /{$request->path()} answered {$response->getStatusCode()}";

        if (! $request->is(...self::FOREIGN_NAMES)) {
            Assert::assertSame([], self::foreignNames($answer), "{$at} with names that aren't snake_case.");
        }

        if ($response->getStatusCode() >= 400) {
            self::checkError($answer, $response->getStatusCode(), $at);
        } elseif (is_array($answer) && $answer !== [] && ! $request->is(...self::OWN_SHAPE, ...self::WEBAUTHN)) {
            Assert::assertArrayHasKey('data', $answer, "{$at} without `data`.");
            Assert::assertSame([], array_values(array_diff(array_keys($answer), ['data', 'meta', 'pagination'])), "{$at} with something next to `data`.");
        }
    }

    /** @return list<string> the properties whose names aren't snake_case, with where they are */
    private static function foreignNames(mixed $answer, string $at = ''): array
    {
        $found = [];

        foreach (is_array($answer) ? $answer : [] as $key => $value) {
            if (is_string($key) && preg_match('/^[a-z0-9]+(_[a-z0-9]+)*$/', $key) !== 1) {
                $found[] = $at.$key;
            } elseif (is_int($key) || ! in_array($key, self::keyedByData(), true) || (is_array($value) && array_is_list($value))) {
                $found = [...$found, ...self::foreignNames($value, "{$at}{$key}.")];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Properties whose keys are data, which nobody converts. The panel's pages have the list.
     *
     * @return list<string>
     */
    public static function keyedByData(): array
    {
        static $names = null;

        if ($names === null) {
            preg_match('/KEYED_BY_DATA = new Set\(\[(.+?)\]\)/s', (string) file_get_contents(resource_path('scripts/lib/wire.ts')), $list);
            preg_match_all("/'(\w+)'/", $list[1] ?? '', $found);
            $names = array_map(Str::snake(...), $found[1]);
        }

        return $names;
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
