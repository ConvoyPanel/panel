<?php

namespace App\Services\Anchor;

use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Models\Node;
use App\Services\Api\JWTService;
use App\Support\Anchor\AnchorConsoleProtocol;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Asks a node's agent to close open consoles, including ones that go through a relay. */
class AnchorConsoleClient
{
    public function __construct(private JWTService $jwt) {}

    /**
     * @param  array{subject?: string, session?: string, vm_id?: int}  $selector  a console has to
     *                                                                            match all of it
     * @param  float  $before  Unix time the access ended. Consoles opened since stay open.
     */
    public function close(Node $node, array $selector, float $before): void
    {
        $base = $node->anchorPublicUrl();

        if (blank($base) || blank($node->anchorSecret()) || blank($node->anchorUuid())) {
            throw new AnchorRequestException(sprintf(
                'Anchor on %s is not reachable: the panel has no address or key for it.',
                $node->name,
            ));
        }

        $token = $this->jwt->issue(
            signingKey: (string) $node->anchorSecret(),
            audience: (string) $node->anchorUuid(),
            identifier: $node->anchorUuid().Str::random(),
            claims: [
                'protocol' => AnchorProtocol::VERSION,
                'console_close' => [...$selector, 'before' => $before],
            ],
            expiresAt: CarbonImmutable::now()->addMinutes(2),
            subject: (string) $node->anchorUuid(),
        )->toString();

        try {
            $response = Http::withOptions($node->anchorHttpOptions())
                ->timeout(AnchorConsoleProtocol::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withToken($token)
                ->post(rtrim((string) $base, '/').AnchorConsoleProtocol::CLOSE);
        } catch (Throwable $exception) {
            throw new AnchorRequestException(sprintf(
                'Could not reach Anchor on %s: %s',
                $node->name,
                $exception->getMessage(),
            ), previous: $exception);
        }

        if (! $response->successful()) {
            throw new AnchorRequestException(sprintf(
                'Anchor on %s refused to close consoles: %s',
                $node->name,
                $response->json('error') ?? 'HTTP '.$response->status(),
            ));
        }
    }
}
