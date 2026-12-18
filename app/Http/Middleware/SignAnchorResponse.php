<?php

namespace App\Http\Middleware;

use App\Services\Anchor\PanelIdentity;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\PanelKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs every response from /api/anchor with the panel's identity key.
 *
 * Anchor refuses a response that isn't signed by the key it pinned, for the
 * nonce it sent, within five minutes of now, and acts as if the panel couldn't
 * be reached. So this sits outside everything else on the group, throttling
 * included, and signs rendered errors too: an Anchor told 401 or 429 by its
 * own panel should know that it was.
 *
 * The response is signed with the key the request names, if the panel holds
 * it, so during a rotation each installation is answered with the key it has
 * pinned. The key goes on the request for the controllers, which describe it
 * in `panel_identity`.
 */
class SignAnchorResponse
{
    public const SIGNER_ATTRIBUTE = 'anchor_panel_key';

    public function __construct(private PanelIdentity $identity) {}

    public function handle(Request $request, Closure $next): Response
    {
        $signer = $this->identity->signerFor($request->header(AnchorProtocol::PANEL_KEY_HEADER));
        $request->attributes->set(self::SIGNER_ATTRIBUTE, $signer);

        $response = $next($request);

        $timestamp = time();
        $content = $response->getContent();

        $signature = $signer->signEncoded(self::message(
            $response->getStatusCode(),
            self::nonce($request),
            $timestamp,
            is_string($content) ? $content : '',
        ));

        $response->headers->set(
            AnchorProtocol::SIGNATURE_HEADER,
            "v1 key={$signer->keyId()} ts={$timestamp} sig={$signature}",
        );

        return $response;
    }

    /** The key signing the response to this request. */
    public static function signer(Request $request): PanelKey
    {
        $signer = $request->attributes->get(self::SIGNER_ATTRIBUTE);

        return $signer instanceof PanelKey ? $signer : app(PanelIdentity::class)->primary();
    }

    /** What a response signature covers. */
    public static function message(int $status, string $nonce, int $timestamp, string $body): string
    {
        return implode("\n", [
            AnchorProtocol::RESPONSE_CONTEXT,
            (string) $status,
            $nonce,
            (string) $timestamp,
            hash('sha256', $body),
        ]);
    }

    /** The request's nonce: 32 lowercase hex digits, or nothing. */
    private static function nonce(Request $request): string
    {
        $nonce = (string) $request->header(AnchorProtocol::NONCE_HEADER, '');

        return preg_match('/^[0-9a-f]{32}$/', $nonce) === 1 ? $nonce : '';
    }
}
