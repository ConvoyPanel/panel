<?php

namespace App\Exceptions\Proxmox;

use App\Enums\Server\FailureCause;
use App\Exceptions\Http\Server\GuestMissingException;
use App\Models\Server;
use GuzzleHttp\Psr7\Message;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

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

    /**
     * Statuses that say Proxmox's API didn't answer: a gateway's own, and pveproxy's for a node or
     * a daemon it couldn't connect to.
     */
    private const UNANSWERED = [502, 503, 504, 595, 596, 599];

    public function __construct(public Response $response)
    {
        parent::__construct($this->prepareMessage($response), $response->status());
    }

    /**
     * Proxmox locks a guest while a backup, a move or another task has it, and has no config for
     * one that isn't built yet. Neither is the node breaking, so both are a 409. Anything else is
     * the node's failure rather than the panel's: a 503 when its Proxmox didn't answer Anchor, a
     * 502 otherwise. Its reason can name the node's internals, so only the admin area gets it.
     */
    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null;
        }

        $cause = FailureCause::classify($this->getMessage());
        $server = $request->route('server');

        [$status, $code, $message] = match (true) {
            $cause === FailureCause::GuestLocked => [
                JsonResponse::HTTP_CONFLICT,
                'server_locked',
                __('The server is busy with another task on its node, such as a backup. Try again when it finishes.'),
            ],
            $cause === FailureCause::GuestMissing => [
                JsonResponse::HTTP_CONFLICT,
                'guest_missing',
                $server instanceof Server && ! $server->lifecycle->isBusy()
                    ? (new GuestMissingException)->getMessage()
                    : __("The server has no virtual machine on its node. If it's still installing, try again when that finishes."),
            ],
            $cause === FailureCause::NodeUnreachable || in_array($this->response->status(), self::UNANSWERED, true) => [
                JsonResponse::HTTP_SERVICE_UNAVAILABLE,
                'node_unreachable',
                $server instanceof Server
                    ? __("Convoy couldn't reach the server's node.")
                    : __("Convoy couldn't reach the node."),
            ],
            default => [
                JsonResponse::HTTP_BAD_GATEWAY,
                'node_error',
                $request->is('api/admin/*', 'api/application/*')
                    ? __('The node refused the request: :reason', ['reason' => $this->reason()])
                    : FailureCause::Other->summary(),
            ],
        };

        return new JsonResponse(['message' => $message, 'code' => $code], $status);
    }

    /** What Proxmox or Anchor gave as the reason, on one line. */
    public function reason(): string
    {
        $errors = $this->parameterErrors();

        if ($errors !== []) {
            return implode(' ', array_map(fn (string $error, string $parameter) => "{$parameter}: {$error}", $errors, array_keys($errors)));
        }

        $message = $this->response->json('message');

        return Str::squish(is_string($message) && trim($message) !== '' ? $message : $this->response->reason());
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
