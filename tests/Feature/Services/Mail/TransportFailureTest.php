<?php

use App\Enums\Mail\MailEncryption;
use App\Services\Mail\TransportFailure;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

function transportFailure(string $message, MailEncryption $encryption = MailEncryption::TLS, string $debug = '', int $port = 587): string
{
    $exception = str_starts_with($message, 'Expected response code')
        ? new UnexpectedResponseException($message)
        : new TransportException($message);
    $exception->appendDebug($debug);

    return TransportFailure::describe($exception, 'smtp.example.com', $port, $encryption);
}

it('names the right encryption when the wrong one was picked', function (): void {
    // The messages are what symfony/mailer says about each server.
    expect(transportFailure('Connection to "smtp.example.com:465" timed out.', port: 465))
        ->toBe('This port expects Implicit TLS.')
        ->and(transportFailure('Connection to "smtp.example.com:2465" timed out.', MailEncryption::NONE, port: 2465))
        ->toBe('The server accepts the connection but says nothing. This port probably expects Implicit TLS.')
        ->and(transportFailure(
            'Connection could not be established with host "ssl://smtp.example.com:587": stream_socket_client(): SSL operation failed with code 1. OpenSSL Error messages:'."\n".'error:0A00010B:SSL routines::wrong version number',
            MailEncryption::SSL,
        ))->toStartWith('smtp.example.com doesn\'t use this encryption on port 587.');
});

it('says what to set when the mail server and the setting disagree', function (): void {
    expect(transportFailure('TLS required but neither TLS or STARTTLS are in use.'))
        ->toBe('smtp.example.com doesn\'t offer STARTTLS, so nothing was sent. Turn on STARTTLS there, or set encryption to None.')
        ->and(transportFailure(
            'Expected response code "250" but got code "530", with message "530 5.7.0 Must issue a STARTTLS command first".',
            MailEncryption::NONE,
        ))->toBe('smtp.example.com only takes encrypted mail. Set encryption to STARTTLS.')
        ->and(transportFailure('Unable to connect with STARTTLS: stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages: error:0A000086:SSL routines::certificate verify failed'))
        ->toBe('The certificate of smtp.example.com isn\'t valid for that name, or isn\'t trusted. Use the name the certificate was made for, or accept a self-signed certificate.');
});

it('gives the server\'s own words for a refused sign-in, once', function (): void {
    $refused = 'Failed to authenticate on SMTP server with username "a" using the following authenticators: "PLAIN", "LOGIN".'
        .' Authenticator "PLAIN" returned "Expected response code "235" but got code "535", with message "%s".".'
        .' Authenticator "LOGIN" returned "Expected response code "334" but got code "535", with message "535 5.7.8 No".".';
    $says = 'The mail server refused the username or password. It answered: ';

    expect(transportFailure(sprintf($refused, '535 5.7.8 Error: authentication failed: (reason unavailable)')))
        ->toBe($says.'535 5.7.8 Error: authentication failed: (reason unavailable)')
        ->and(transportFailure(sprintf($refused, "535-5.7.8 Username and Password not accepted. For more, go to\r\n535 5.7.8  https://support.google.com/mail")))
        ->toBe($says.'535 5.7.8 Username and Password not accepted. For more, go to https://support.google.com/mail');
});

it('tells the ways a server doesn\'t answer apart', function (string $message, string $debug, string $says): void {
    expect(transportFailure($message, debug: $debug))->toBe($says);
})->with([
    'a closed port' => [
        'Connection could not be established with host "smtp.example.com:587": stream_socket_client(): Unable to connect to smtp.example.com:587 (Connection refused)',
        '',
        'smtp.example.com refused the connection on port 587. Check the port, and that the mail server accepts connections from the panel.',
    ],
    'a port behind a firewall' => [
        'Connection could not be established with host "smtp.example.com:587": stream_socket_client(): Unable to connect to smtp.example.com:587 (Connection timed out)',
        '',
        'smtp.example.com didn\'t answer on port 587. Check the port, and that no firewall blocks it. Many hosting providers block port 25.',
    ],
    'a refused recipient' => [
        'Expected response code "250/251/252" but got code "550", with message "550 5.1.1 User unknown".',
        '',
        'The mail server refused the message. It answered: 550 5.1.1 User unknown',
    ],
    'a server that went quiet later' => [
        'Connection to "smtp.example.com:587" timed out.',
        '[2026-12-24T00:00:00Z] < 220 mail ESMTP',
        'Connection to "smtp.example.com:587" timed out.',
    ],
]);
