<?php

namespace App\Exceptions\Proxmox;

use App\Enums\Server\FailureCause;
use App\Exceptions\Http\Node\UnreachableNodeResponse;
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

    /** Less than this is not what makes a token that is good for two minutes invalid. */
    private const CLOCK_TOLERANCE_SECONDS = 45;

    public function __construct(public Response $response)
    {
        parent::__construct($this->prepareMessage($response), $response->status());
    }

    /**
     * A refusal that passes on its own answers with what is in the way. Proxmox locks a
     * guest while a backup, a move or another task has it, and that isn't the panel
     * breaking. Anything else stays a 500: its message can name the node's internals.
     */
    public function render(Request $request): ?JsonResponse
    {
        if ($this->isAgentFailure()) {
            return UnreachableNodeResponse::for($request);
        }

        if (! $request->expectsJson() || FailureCause::classify($this->getMessage()) !== FailureCause::GuestLocked) {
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

    /**
     * Whether the call got no further than the node's agent, which refused the
     * panel's token or couldn't reach Proxmox. For anyone waiting on the call
     * that is a node that can't be reached.
     */
    public function isAgentFailure(): bool
    {
        return str_starts_with($this->response->reason(), self::AGENT_PREFIX)
            && ($this->response->status() === 401 || $this->response->status() >= 500);
    }

    /**
     * How many seconds the node's clock is ahead of the panel's, when that is
     * why the agent refused the panel's token. Null for any other failure.
     */
    public function clockDifference(): ?int
    {
        if ($this->response->status() !== 401 || ! str_starts_with($this->response->reason(), self::AGENT_PREFIX)) {
            return null;
        }

        $date = strtotime($this->response->header('Date'));
        $difference = $date === false ? 0 : $date - now()->getTimestamp();

        return abs($difference) < self::CLOCK_TOLERANCE_SECONDS ? null : $difference;
    }

    protected function prepareMessage(Response $response): string
    {
        $reason = $response->reason();
        $difference = $this->clockDifference();

        if ($difference !== null) {
            $minutes = max(1, (int) round(abs($difference) / 60));

            return sprintf(
                "The node's clock is %d %s %s. Anchor refused the call: %s",
                $minutes,
                $minutes === 1 ? 'minute' : 'minutes',
                $difference > 0 ? 'ahead' : 'behind',
                substr($reason, strlen(self::AGENT_PREFIX)),
            );
        }

        if (str_starts_with($reason, self::AGENT_PREFIX)) {
            return $reason;
        }

        $summary = Message::bodySummary($response->toPsrResponse());

        return $summary === null ? $reason : "{$reason}:\n{$summary}\n";
    }
}
