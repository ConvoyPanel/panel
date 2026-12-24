<?php

namespace App\Services\Anchor;

use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Api\JWTService;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks an installation to send its heartbeat now, to the address the panel has
 * today. That is how one learns a new address when nothing answers at the old
 * one anymore, and how it is made to try settings again that it refused.
 */
class AnchorCheckInService
{
    /** Anchor gives the panel 20 seconds to answer the heartbeat. */
    private const TIMEOUT_SECONDS = 30;

    public function __construct(private JWTService $jwt) {}

    /**
     * Returns once Anchor's heartbeat went through and is recorded, or once
     * the reason it didn't is.
     *
     * @throws AnchorRequestException when Anchor itself can't be asked
     */
    public function checkIn(Node|Relay $anchor): void
    {
        $url = $anchor->anchorPublicUrl();

        if (blank($url) || blank($anchor->anchorSecret()) || blank($anchor->anchorUuid())) {
            throw new AnchorRequestException(sprintf(
                'Anchor on %s is not reachable: the panel has no address or key for it.',
                $anchor->anchorName(),
            ));
        }

        try {
            $response = $anchor->anchorHttp()
                ->timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withToken($this->token($anchor))
                ->post(rtrim($url, '/').AnchorProtocol::CHECK_IN);
        } catch (Throwable $exception) {
            throw new AnchorRequestException(sprintf(
                'Could not reach Anchor on %s: %s',
                $anchor->anchorName(),
                $exception->getMessage(),
            ), previous: $exception);
        }

        if ($response->successful()) {
            return;
        }

        $reason = $response->json('error');

        // 502: it asked the panel and got no answer. 400: it won't ask at this address.
        if (! in_array($response->status(), [400, 502], true) || ! is_string($reason)) {
            throw new AnchorRequestException(sprintf(
                'Anchor on %s refused the check-in: %s',
                $anchor->anchorName(),
                is_string($reason) ? $reason : 'HTTP '.$response->status(),
            ), $response->status());
        }

        $anchor->recordAnchorConfigError([
            'revision' => $anchor->anchorSettingsRevision(),
            'message' => Str::limit($reason, 2000),
            'retrying' => true,
        ]);
    }

    /**
     * Have a node try the panel's settings again.
     *
     * One with an Anchor that can't be asked to check in does it with its next
     * heartbeat, which comes within a minute if it reaches the panel at all.
     *
     * @throws AnchorRequestException
     */
    public function retry(Node $node): void
    {
        $error = $node->anchorConfigError();

        // Refused for good: Anchor only looks at these settings again under another revision.
        if ($error !== null && $error['revision'] === $node->anchorSettingsRevision() && ! ($error['retrying'] ?? false)) {
            $node->increment('agent_settings_resent');
        }

        if ($node->anchorCan(AnchorProtocol::CHECK_IN_CAPABILITY)) {
            $this->checkIn($node);
        }
    }

    private function token(Node|Relay $anchor): string
    {
        return $this->jwt->issue(
            signingKey: (string) $anchor->anchorSecret(),
            audience: (string) $anchor->anchorUuid(),
            identifier: $anchor->anchorUuid().Str::random(),
            claims: [
                'protocol' => AnchorProtocol::VERSION,
                'check_in' => ['panel_url' => $anchor->anchorDeliveredSettings()['panel_url']],
            ],
            expiresAt: CarbonImmutable::now()->addMinutes(2),
            subject: (string) $anchor->anchorUuid(),
        )->toString();
    }
}
