<?php

namespace App\Services\Mail;

use App\Enums\Mail\MailEncryption;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/**
 * Says why a test message didn't go out. The transport's own message is a PHP warning when the
 * connection fails ("stream_socket_client(): php_network_getaddresses: ..."), and wraps the mail
 * server's answer in the library's words when the server refuses.
 */
class TransportFailure
{
    public static function describe(Throwable $e, string $host, int $port, MailEncryption $encryption): string
    {
        $message = $e->getMessage();
        $server = ['host' => $host, 'port' => $port];
        $says = fn (string ...$needles) => Str::contains($message, $needles, ignoreCase: true);

        // Connected, but nothing came back in time. A server that can't be reached at all fails
        // earlier, with "Connection could not be established".
        $wentQuiet = preg_match('/^Connection to "[^"]*" timed out\./', $message) === 1;

        // First: connecting and TLS failures both start with "Connection could not be established".
        return match (true) {
            // It said something first, so the port and the encryption are right.
            $wentQuiet && self::wasGreeted($e) => $message,
            // The server waits for a TLS handshake while the panel waits for its greeting.
            $wentQuiet && $encryption !== MailEncryption::SSL => $port === 465
                ? __('This port expects Implicit TLS.')
                : __('The server accepts the connection but says nothing. This port probably expects Implicit TLS.'),
            $says('getaddrinfo', 'Name or service not known', 'No such host') => __('No server has the name :host. Check the host.', $server),
            $says('Connection refused') => __(':host refused the connection on port :port. Check the port, and that the mail server accepts connections from the panel.', $server),
            $says('timed out') => __(':host didn\'t answer on port :port. Check the port, and that no firewall blocks it. Many hosting providers block port 25.', $server),
            $says('No route to host', 'Network is unreachable') => __('The panel can\'t reach :host. Check its network and the host.', $server),
            $says('certificate') => __('The certificate of :host isn\'t valid for that name, or isn\'t trusted. Use the name the certificate was made for, or accept a self-signed certificate.', $server),
            $says('TLS required') => __(':host doesn\'t offer STARTTLS, so nothing was sent. Turn on STARTTLS there, or set encryption to None.', $server),
            // "530 Must issue a STARTTLS command first"
            $encryption === MailEncryption::NONE && $says('STARTTLS') => __(':host only takes encrypted mail. Set encryption to STARTTLS.', $server),
            $says('wrong version number', 'STARTTLS', 'SSL operation failed') => __(':host doesn\'t use this encryption on port :port. STARTTLS usually goes with port 587, implicit TLS with 465 and none with 25.', $server),
            $says('Failed to authenticate') => self::withAnswer(__('The mail server refused the username or password.'), $message),
            $says('Failed to find an authenticator') => __('The mail server doesn\'t offer a way to sign in here. Check the encryption, or leave the username blank.'),
            $e instanceof UnexpectedResponseException => self::withAnswer(__('The mail server refused the message.'), $message),
            $says('closed unexpectedly') => __(':host closed the connection. Check the port and the encryption.', $server),
            default => $message,
        };
    }

    /**
     * Adds the server's own answer ("535 5.7.8 Authentication failed"), which says what no general
     * sentence can.
     */
    private static function withAnswer(string $sentence, string $message): string
    {
        if (preg_match('/with message "(\d{3}[^"]*)"/', $message, $match) !== 1) {
            return $sentence;
        }

        // "535-5.7.8 First line\r\n535 5.7.8 second line", as one sentence with one code.
        $answer = preg_replace(['/\s*\n\d{3}[ -](\d\.\d+\.\d+ )?/', '/^(\d{3})-/'], [' ', '$1 '], trim($match[1]));

        return $sentence.' '.__('It answered: :answer', ['answer' => Str::squish((string) $answer)]);
    }

    private static function wasGreeted(Throwable $e): bool
    {
        return method_exists($e, 'getDebug') && preg_match('/< 220[ -]/', $e->getDebug()) === 1;
    }
}
