<?php

namespace App\Services\Mail;

use App\Enums\Mail\MailEncryption;
use Throwable;

/**
 * What a failed test message says on the mail settings screen.
 *
 * Mostly the mail library's own words, which name the refusal. This covers the three mistakes where
 * they don't help: the two ways to pick the wrong encryption, and a refused sign-in, which comes as
 * one long sentence for each way the library tried.
 */
class MailFailure
{
    public static function describe(Throwable $exception, MailEncryption $encryption): string
    {
        $message = $exception->getMessage();

        // The server waits for a TLS handshake while the panel waits for its greeting, so all that
        // comes of it is a timeout. An unreachable server fails before this, with another message.
        if ($encryption !== MailEncryption::SSL
            && preg_match('/^Connection to "[^"]*:(\d+)" timed out\./', $message, $match)
            && ! self::wasGreeted($exception)
        ) {
            return $match[1] === '465'
                ? __('This port expects Implicit TLS.')
                : __('The server accepts the connection but says nothing. This port probably expects Implicit TLS.');
        }

        if ($encryption === MailEncryption::SSL && str_contains($message, 'wrong version number')) {
            return __('This port doesn\'t start with TLS. Choose STARTTLS.');
        }

        if (str_starts_with($message, 'Failed to authenticate')
            && preg_match('/ with message "(.*?)"\.(?:"\.| Authenticator "|$)/s', $message, $match)
        ) {
            // "535-5.7.8 First line\r\n535 5.7.8 second line", as one sentence with one code.
            return (string) preg_replace(['/\s*\n\d{3}[ -](\d\.\d+\.\d+ )?/', '/^(\d{3})-/'], [' ', '$1 '], trim($match[1]));
        }

        return $message;
    }

    private static function wasGreeted(Throwable $exception): bool
    {
        return method_exists($exception, 'getDebug') && preg_match('/< 220[ -]/', $exception->getDebug()) === 1;
    }
}
