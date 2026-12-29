<?php

namespace App\Support\Outbound;

use App\Exceptions\Outbound\BadRedirectException;
use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Follows the redirects of a URL that a node is going to fetch. The node would follow them wherever
 * they lead, so the panel asks the {@see DestinationGuard} about each, and gives the node the last.
 *
 * A name that changes in between, or a server that answers the node something else, stays possible.
 */
class RedirectFollower
{
    private const MAX_REDIRECTS = 10;

    public function __construct(private DestinationGuard $guard) {}

    /**
     * The URL that `$url` ends at.
     *
     * @throws BadRedirectException
     * @throws BlockedDestinationException
     * @throws UnresolvedHostException
     */
    public function follow(string $url): string
    {
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $location = $this->locationOf($url);

            if ($location === null) {
                return $url;
            }

            try {
                $next = UriResolver::resolve(new Uri($url), new Uri($location));
            } catch (InvalidArgumentException) {
                throw BadRedirectException::notToTheWeb();
            }

            // wget, which a node downloads with, also follows one to FTP.
            if (! in_array($next->getScheme(), ['http', 'https'], true) || $next->getHost() === '') {
                throw BadRedirectException::notToTheWeb();
            }

            $url = (string) $next;
        }

        throw BadRedirectException::endless();
    }

    /** Where `$url` redirects to. Null when it's the end, or when the panel can't reach it: a node may. */
    private function locationOf(string $url): ?string
    {
        $address = $this->guard->addressFor($url);
        $head = null;

        try {
            // Not a HEAD request, which some servers refuse or answer differently. The headers say
            // everything, so it ends with them rather than downloading an ISO.
            $response = Http::connectTimeout(5)
                ->timeout(10)
                ->withoutRedirecting()
                ->withOptions([
                    'on_headers' => function (ResponseInterface $response) use (&$head): void {
                        $head = $response;

                        throw new RuntimeException('Only the headers are needed.');
                    },
                    ...($address === null ? [] : ['curl' => [
                        CURLOPT_CONNECT_TO => [str_contains($address, ':') ? "::[{$address}]:" : "::{$address}:"],
                    ]]),
                ])
                ->get($url);

            $head = $response->toPsrResponse();
        } catch (Throwable $e) {
            if ($head === null) {
                return $e instanceof ConnectionException ? null : throw $e;
            }
        }

        $isRedirect = in_array($head->getStatusCode(), [301, 302, 303, 307, 308], true);

        return $isRedirect && $head->hasHeader('Location') ? $head->getHeaderLine('Location') : null;
    }
}
