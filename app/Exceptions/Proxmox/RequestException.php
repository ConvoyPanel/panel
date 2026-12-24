<?php

namespace App\Exceptions\Proxmox;

use App\Enums\Server\FailureCause;
use App\Exceptions\Http\Server\GuestMissingException;
use GuzzleHttp\Psr7\Message;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    private const SUMMARY_LENGTH = 1000;

    public function __construct(public Response $response)
    {
        parent::__construct($this->prepareMessage($response), $response->status());
    }

    /**
     * A refusal that passes on its own answers with what is in the way. Proxmox locks a
     * guest while a backup, a move or another task has it, and that isn't the panel
     * breaking. Nor is a guest that was deleted in Proxmox. Anything else stays a 500:
     * its message can name the node's internals.
     */
    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null;
        }

        $cause = FailureCause::classify($this->getMessage());

        if ($cause === FailureCause::GuestMissing) {
            $missing = new GuestMissingException;

            return new JsonResponse([
                'message' => $missing->getMessage(),
                'code' => $missing->errorCode(),
            ], $missing->getStatusCode());
        }

        if ($cause !== FailureCause::GuestLocked) {
            return null;
        }

        return new JsonResponse([
            'message' => __('The server is busy with another task on its node, such as a backup. Try again when it finishes.'),
            'code' => 'server_locked',
        ], JsonResponse::HTTP_CONFLICT);
    }

    /**
     * What Proxmox found wrong with the parameters it was sent, by its own names for them. Empty
     * when it refused the call for any other reason.
     *
     * @return array<string, string>
     */
    public function parameterErrors(): array
    {
        $errors = $this->response->status() === 400 ? $this->response->json('errors') : null;

        return is_array($errors) ? array_map(fn ($error) => trim((string) $error), array_filter($errors, is_string(...))) : [];
    }

    protected function prepareMessage(Response $response): string
    {
        $reason = $response->reason();

        if (str_starts_with($reason, self::AGENT_PREFIX)) {
            return $reason;
        }

        // Long enough for the names of the parameters it refused, which come last.
        $summary = Message::bodySummary($response->toPsrResponse(), self::SUMMARY_LENGTH);

        return $summary === null ? $reason : "{$reason}:\n{$summary}\n";
    }
}
