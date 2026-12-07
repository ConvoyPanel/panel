<?php

namespace App\Exceptions\Proxmox;

use GuzzleHttp\Psr7\Message;
use Illuminate\Http\Client\Response;

/**
 * Proxmox, or the node's agent on its way there, refused a call.
 *
 * The message is the reason phrase, which is where Proxmox puts its error,
 * and a summary of the body, which is where it puts parameter errors. The
 * agent's own refusals are a sentence already, prefixed with
 * {@see self::AGENT_PREFIX}, and their body only repeats it.
 */
class RequestException extends \Exception
{
    public const AGENT_PREFIX = 'Anchor: ';

    public function __construct(public Response $response)
    {
        parent::__construct($this->prepareMessage($response), $response->status());
    }

    protected function prepareMessage(Response $response): string
    {
        $reason = $response->reason();

        if (str_starts_with($reason, self::AGENT_PREFIX)) {
            return $reason;
        }

        $summary = Message::bodySummary($response->toPsrResponse());

        return $summary === null ? $reason : "{$reason}:\n{$summary}\n";
    }
}
