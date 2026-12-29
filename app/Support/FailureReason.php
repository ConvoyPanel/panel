<?php

namespace App\Support;

use App\Enums\Server\FailureCause;
use App\Exceptions\Proxmox\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns a failure message from Proxmox, Anchor or a job into one that can be
 * stored and shown.
 *
 * What arrives is whatever the exception said: a Proxmox reason phrase with
 * the response body after it as JSON, an Anchor error that quotes the URL it
 * fetched, a line of task log. Some of it is secret. A migration artifact's
 * URL carries a token that downloads the guest's whole disk, so a message is
 * redacted before it is stored, and again before it is shown in case it was
 * stored before this existed.
 */
final class FailureReason
{
    /** Long enough for Proxmox's longest one-line errors, short enough for a notice. */
    public const MAX_LENGTH = 300;

    private const REDACTED = '[redacted]';

    /**
     * The message as an admin sees it: Proxmox's JSON unwrapped to its
     * message, secrets removed, on one line and capped. Null when there is
     * nothing left to say.
     */
    public static function clean(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        $message = self::unwrapJson(self::redact(self::withoutCurl($message)));
        $message = trim((string) preg_replace('/\s+/u', ' ', $message));

        return $message === '' ? null : Str::limit($message, self::MAX_LENGTH - 1, '…');
    }

    /**
     * Why a call to a node failed. A node that didn't answer is said to be that: the address and the
     * error are for the log and the node's own page.
     */
    public static function ofCall(Throwable $exception): ?string
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof RequestException && $exception->isUnanswered())
                ? __("Convoy couldn't reach the node.")
                : self::clean($exception->getMessage());
    }

    /**
     * cURL's own sentence names the cause (refused, timed out, certificate).
     * The error number, the link and the URL around it are for a log.
     */
    public static function withoutCurl(string $message): string
    {
        return (string) preg_replace('~cURL error \d+: (.+?)(?: \(see https?://[^\s)]+\)(?: for https?://\S+)?)?(?=$|\R)~i', '$1', $message);
    }

    /**
     * Removes what could let someone in: query strings and credentials in
     * URLs, JSON web tokens, bearer tokens, and anything given as a token,
     * secret, password or signature.
     */
    public static function redact(string $message): string
    {
        $patterns = [
            // A URL's query string and fragment are where its tokens go. Not
            // the punctuation after them, which belongs to the sentence.
            '~\b(https?://[^\s?#"\'<>()]+)[?#](?:[^\s"\'<>()]*[^\s"\'<>().,;:!?])?~i' => '$1',
            // user:password@ in a URL.
            '~\b(https?://)[^\s/@"\'<>]+@~i' => '$1',
            '~\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*~' => self::REDACTED,
            '~\b(Bearer|PVEAPIToken)[ =]\S+~i' => '$1 '.self::REDACTED,
            // The same names as keys of a JSON body.
            '~"([\w-]*(?:token|secret|password|passwd|signature)[\w-]*)"(\s*:\s*)"(?:[^"\\\\]|\\\\.)*"~i' => '"$1"$2"'.self::REDACTED.'"',
            '~\b([\w-]*(?:token|secret|password|passwd|signature)[\w-]*)(\s*[=:]\s*)(?!\[redacted\])[^\s,;&"\']+~i' => '$1$2'.self::REDACTED,
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $message);
    }

    /**
     * The cause as a step's failure reads to anyone. A restore that may have
     * got as far as the disks says so, since the server may not be what it
     * was before or what the backup holds.
     */
    public static function sentence(FailureCause $cause, string $step, bool $hasStarted = true): string
    {
        if ($step === 'shut-down-vm' || ($step === 'restore-backup' && ! $hasStarted)) {
            return __(':cause Nothing was restored.', ['cause' => $cause->summary()]);
        }

        if ($step === 'apply-settings') {
            return __(":cause The backup was restored, but the server's plan, network and firewall settings weren't applied, so it can't be started yet. An administrator can apply them again.", ['cause' => $cause->summary()]);
        }

        if ($step === 'restore-backup' && ! $cause->stopsRestoreBeforeDisks()) {
            return __(":summary The server's disks may have been changed.", ['summary' => $cause->summary()]);
        }

        return $cause->summary();
    }

    /** The cause, for messages stored before the cause was. */
    public static function cause(?string $code, ?string $message): FailureCause
    {
        return FailureCause::tryFrom((string) $code) ?? FailureCause::classify($message);
    }

    /**
     * Proxmox puts its error in the reason phrase and again in the body,
     * which {@see RequestException} appends as JSON:
     * `… does not exist:\n{"data":null,"message":"… does not exist\n"}`. A
     * parameter error has only `errors` in the body. Guzzle cuts the body at
     * 120 characters, so the JSON is often not whole.
     */
    private static function unwrapJson(string $message): string
    {
        $start = strpos($message, '{');

        if ($start === false) {
            return $message;
        }

        $before = rtrim(substr($message, 0, $start), " \t\n\r:.");
        $detail = self::jsonDetail(trim(substr($message, $start)));

        if ($detail === null) {
            // Not JSON after all: leave the message as it was.
            return $message;
        }

        $normalize = fn (string $text): string => strtolower(trim((string) preg_replace('/\s+/u', ' ', $text), " .:\n"));

        return match (true) {
            $detail === '' => $before,
            $before === '' => $detail,
            str_contains($normalize($before), $normalize($detail)) => $before,
            str_contains($normalize($detail), $normalize($before)) => $detail,
            default => "{$before}: {$detail}",
        };
    }

    /**
     * What a JSON body says: its `message`, or its parameter `errors` as
     * `name: error` pairs. Empty for a body that says nothing, null for text
     * that isn't a Proxmox or Anchor body.
     */
    private static function jsonDetail(string $json): ?string
    {
        $json = (string) preg_replace('/\s*\(truncated\.\.\.\)\s*$/', '', $json);
        $decoded = json_decode($json, true);

        if (is_array($decoded)) {
            $parts = [];

            foreach (['message', 'error'] as $key) {
                if (is_string($decoded[$key] ?? null) && trim($decoded[$key]) !== '') {
                    $parts[] = trim($decoded[$key]);
                }
            }

            $errors = [];

            if (is_array($decoded['errors'] ?? null)) {
                foreach ($decoded['errors'] as $name => $error) {
                    $errors[] = is_string($error) ? "{$name}: ".trim($error) : (string) $name;
                }
            }

            $message = implode('; ', $parts);

            return match (true) {
                $errors === [] => $message,
                $message === '' => implode('; ', $errors),
                default => rtrim($message, '. ').': '.implode('; ', $errors),
            };
        }

        // Cut short: read the message out of what there is.
        if (preg_match('/"(?:message|error)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)/', $json, $matches) === 1) {
            return trim(stripcslashes($matches[1]));
        }

        return str_starts_with($json, '{"') ? '' : null;
    }
}
