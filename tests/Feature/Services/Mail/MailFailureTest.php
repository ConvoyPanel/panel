<?php

use App\Enums\Mail\MailEncryption;
use App\Services\Mail\MailFailure;
use Symfony\Component\Mailer\Exception\TransportException;

function mailFailure(string $message, MailEncryption $encryption = MailEncryption::TLS, string $debug = ''): string
{
    $exception = new TransportException($message);
    $exception->appendDebug($debug);

    return MailFailure::describe($exception, $encryption);
}

it('names the right encryption when the wrong one was picked', function () {
    // The messages are what symfony/mailer says about each server.
    expect(mailFailure('Connection to "smtp.example.com:465" timed out.'))
        ->toBe('This port expects Implicit TLS.')
        ->and(mailFailure('Connection to "smtp.example.com:2465" timed out.', MailEncryption::NONE))
        ->toBe('The server accepts the connection but says nothing. This port probably expects Implicit TLS.')
        ->and(mailFailure(
            'Connection could not be established with host "ssl://smtp.example.com:587": stream_socket_client(): SSL operation failed with code 1. OpenSSL Error messages:'."\n".'error:0A00010B:SSL routines::wrong version number',
            MailEncryption::SSL,
        ))->toBe('This port doesn\'t start with TLS. Choose STARTTLS.');
});

it('gives the server\'s own words for a refused sign-in, once', function () {
    $refused = 'Failed to authenticate on SMTP server with username "a" using the following authenticators: "PLAIN", "LOGIN".'
        .' Authenticator "PLAIN" returned "Expected response code "235" but got code "535", with message "%s".".'
        .' Authenticator "LOGIN" returned "Expected response code "334" but got code "535", with message "535 5.7.8 No".".';

    expect(mailFailure(sprintf($refused, '535 5.7.8 Error: authentication failed: (reason unavailable)')))
        ->toBe('535 5.7.8 Error: authentication failed: (reason unavailable)')
        ->and(mailFailure(sprintf($refused, "535-5.7.8 Username and Password not accepted. For more, go to\r\n535 5.7.8  https://support.google.com/mail")))
        ->toBe('535 5.7.8 Username and Password not accepted. For more, go to  https://support.google.com/mail');
});

it('leaves everything else as the library says it', function (string $message, string $debug) {
    expect(mailFailure($message, debug: $debug))->toBe($message);
})->with([
    'a closed port' => ['Connection could not be established with host "smtp.example.com:587": stream_socket_client(): Unable to connect to smtp.example.com:587 (Connection refused)', ''],
    'a refused recipient' => ['Expected response code "250/251/252" but got code "550", with message "550 5.1.1 User unknown".', ''],
    'a server that went quiet later' => ['Connection to "smtp.example.com:587" timed out.', '[2026-12-24T00:00:00Z] < 220 mail ESMTP'],
]);
