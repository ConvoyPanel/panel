<?php

namespace App\Services\Anchor;

use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Models\Node;
use App\Services\Api\JWTService;
use App\Support\Anchor\AnchorPortForwardProtocol;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Hands a node's agent the complete set of port forwards it should apply. The
 * token pins the hash of the body, so a captured one can't apply a different
 * set.
 */
class AnchorPortForwardClient
{
    public function __construct(private JWTService $jwt) {}

    /**
     * @param  string  $body  JSON, `{"forwards": [...]}`
     * @return list<array{protocol: string, port: int, reason: string}> the forwards the agent
     *                                                                  left out, such as one on a
     *                                                                  port the node itself uses
     */
    public function apply(Node $node, string $body): array
    {
        $base = $node->anchorPublicUrl();

        if (blank($base) || blank($node->anchorSecret()) || blank($node->anchorUuid())) {
            throw new AnchorRequestException(sprintf(
                'Anchor on %s is not reachable: the panel has no address or key for it.',
                $node->name,
            ));
        }

        $url = rtrim((string) $base, '/').AnchorPortForwardProtocol::PORT_FORWARDS;

        try {
            $response = Http::withOptions($node->anchorHttpOptions())
                ->timeout(AnchorPortForwardProtocol::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withToken($this->token($node, hash('sha256', $body)))
                ->withBody($body, 'application/json')
                ->put($url);
        } catch (Throwable $exception) {
            throw new AnchorRequestException(sprintf(
                'Could not reach Anchor on %s: %s',
                $node->name,
                $exception->getMessage(),
            ), previous: $exception);
        }

        if (! $response->successful()) {
            throw new AnchorRequestException(sprintf(
                'Anchor on %s refused the port forwards: %s',
                $node->name,
                $response->json('error') ?? 'HTTP '.$response->status(),
            ));
        }

        return array_values($response->json('refused') ?? []);
    }

    private function token(Node $node, string $sha256): string
    {
        return $this->jwt->issue(
            signingKey: (string) $node->anchorSecret(),
            audience: (string) $node->anchorUuid(),
            identifier: $node->anchorUuid().Str::random(),
            claims: [
                'protocol' => AnchorProtocol::VERSION,
                'port_forwards' => ['sha256' => $sha256],
            ],
            expiresAt: CarbonImmutable::now()->addMinutes(2),
            subject: (string) $node->anchorUuid(),
        )->toString();
    }
}
