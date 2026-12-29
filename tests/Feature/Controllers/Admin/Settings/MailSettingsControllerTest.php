<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Mail\MailEncryption;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Mail\MailConfigurator;
use App\Services\Mail\TestMailMessage;
use App\Settings\MailSettings;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

beforeEach(function (): void {
    $this->user = User::factory()->create(['is_root_admin' => true]);
});

/**
 * Clear the stored settings. The install migration imports whatever MAIL_* the environment
 * already had, so a test about the *unset* state has to blank them rather than assume them.
 */
function blankMailSettings(): void
{
    $settings = app(MailSettings::class);
    $settings->host = '';
    $settings->username = '';
    $settings->password = '';
    $settings->from_address = '';
    $settings->from_name = '';
    $settings->save();
}

/**
 * Run the install migration that copies MAIL_* into the stored settings.
 *
 * It reads config at the moment it runs, so a caller sets the mailer up first. Resolved fresh
 * out of the file because it is an anonymous class with no name to reference, and the settings
 * instance is forgotten afterwards so the next read comes from the row the migrator wrote
 * rather than from the copy that was in the container before it.
 */
function importMailSettingsFromEnvironment(): void
{
    $migration = require database_path(
        'settings/2026_09_07_180000_import_mail_settings_from_environment.php',
    );

    $migration->up();

    app()->forgetInstance(MailSettings::class);
}

it('adopts the environment SMTP settings when it is installed', function (): void {
    // The suite pins MAIL_MAILER=array so no test can send, and the import declines to run
    // against anything but smtp -- so by the time RefreshDatabase has migrated, the import this
    // test is about has already skipped itself. Asserting on the state it left behind was
    // therefore asserting on a migration that never ran. Point the config at a relay and run it
    // here instead, so the behavior under test is the one being exercised.
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.example.com',
        'mail.mailers.smtp.port' => 587,
        'mail.mailers.smtp.username' => 'postmaster',
        'mail.from.address' => 'panel@example.com',
        'mail.from.name' => 'Convoy',
    ]);

    blankMailSettings();
    importMailSettingsFromEnvironment();

    // The whole point of importing rather than cascading: after install the form shows what is
    // actually being used, so an empty host can be trusted to mean "nothing is set".
    $this->actingAs($this->user)
        ->getJson('/api/admin/settings/mail')
        ->assertOk()
        ->assertJsonPath('data.host', 'smtp.example.com')
        ->assertJsonPath('data.port', 587)
        ->assertJsonPath('data.from_address', 'panel@example.com')
        ->assertJsonPath('data.configured', true);
});

it('reports that nothing can deliver once the form is cleared', function (): void {
    // `array` accepts every message and delivers none, which is exactly the state the screen
    // must not describe as working.
    blankMailSettings();
    config()->set('mail.default', 'array');

    $this->actingAs($this->user)
        ->getJson('/api/admin/settings/mail')
        ->assertOk()
        ->assertJsonPath('data.host', '')
        ->assertJsonPath('data.password_set', false)
        ->assertJsonPath('data.configured', false);
});

it('does not fall back to MAIL_* once the form is cleared', function (): void {
    // The install migration imported whatever MAIL_* held, so the form is the only place SMTP
    // comes from. A blank host with MAIL_HOST still set in the environment means the operator
    // cleared it deliberately — reading it back would restore the second source of truth this
    // whole change removed.
    blankMailSettings();
    config()->set('mail.default', 'smtp');
    config()->set('mail.mailers.smtp.host', 'smtp.example.com');

    $this->actingAs($this->user)
        ->getJson('/api/admin/settings/mail')
        ->assertOk()
        ->assertJsonPath('data.host', '')
        ->assertJsonPath('data.configured', false);
});

it('counts a transport this screen does not own as configured', function (): void {
    // ses/postmark/resend carry credentials there are no fields for here. Reporting "not
    // configured" would send an operator to fix an outage they do not have.
    blankMailSettings();
    config()->set('mail.default', 'ses');

    $this->actingAs($this->user)
        ->getJson('/api/admin/settings/mail')
        ->assertOk()
        ->assertJsonPath('data.configured', true);
});

it('does not count a non-delivering transport as configured', function (): void {
    // `log` writes to a file and reports success. Treating it as working would be the
    // single most misleading thing this screen could say.
    blankMailSettings();
    config()->set('mail.default', 'log');

    $this->actingAs($this->user)
        ->getJson('/api/admin/settings/mail')
        ->assertOk()
        ->assertJsonPath('data.configured', false);
});

it('stores what it was given', function (): void {
    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/mail', [
            'host' => 'smtp.example.com',
            'port' => 465,
            'username' => 'postmaster',
            'password' => 'hunter2',
            'encryption' => 'ssl',
            'from_address' => 'panel@example.com',
            'from_name' => 'Convoy',
        ])
        ->assertOk()
        ->assertJsonPath('data.host', 'smtp.example.com')
        ->assertJsonPath('data.encryption', 'ssl')
        ->assertJsonPath('data.password_set', true)
        ->assertJsonPath('data.configured', true);

    $settings = app(MailSettings::class)->refresh();

    expect($settings->encryption)->toBe(MailEncryption::SSL)
        ->and($settings->password)->toBe('hunter2')
        ->and($settings->isConfigured())->toBeTrue();
});

it('never returns the password it stores', function (): void {
    $this->actingAs($this->user)->putJson('/api/admin/settings/mail', [
        'host' => 'smtp.example.com',
        'port' => 587,
        'password' => 'hunter2',
        'encryption' => 'tls',
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
    ]);

    // Write-only across the API: an admin session must not be usable to read back a
    // relay credential somebody else typed.
    $body = $this->actingAs($this->user)->getJson('/api/admin/settings/mail')->json('data');

    expect($body)->not->toHaveKey('password')
        ->and(json_encode($body))->not->toContain('hunter2');
});

it('keeps the stored password when the key is absent', function (): void {
    $settings = app(MailSettings::class);
    $settings->host = 'smtp.example.com';
    $settings->password = 'hunter2';
    $settings->from_address = 'panel@example.com';
    $settings->from_name = 'Convoy';
    $settings->save();

    // The screen cannot echo a password it was never sent, so "change the port" must not
    // silently blank the credential.
    $this->actingAs($this->user)->putJson('/api/admin/settings/mail', [
        'host' => 'smtp.example.com',
        'port' => 2525,
        'encryption' => 'tls',
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
    ])->assertOk()->assertJsonPath('data.password_set', true);

    expect(app(MailSettings::class)->refresh()->password)->toBe('hunter2');
});

it('clears the credential along with the host', function (): void {
    $settings = app(MailSettings::class);
    $settings->host = 'smtp.example.com';
    $settings->password = 'hunter2';
    $settings->save();

    config()->set('mail.default', 'array');

    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/mail', ['host' => ''])
        ->assertOk()
        ->assertJsonPath('data.password_set', false)
        ->assertJsonPath('data.configured', false);

    // Keeping a relay password for a relay the panel no longer talks to would be a
    // credential retained for no reason.
    expect(app(MailSettings::class)->refresh()->password)->toBe('');
});

it('stores the encryption mode as its backing value', function (): void {
    // laravel-settings resolves an EnumCast for a typed enum property on its own, so the
    // column keeps holding the same string a plain `string` property would have.
    $this->actingAs($this->user)->putJson('/api/admin/settings/mail', [
        'host' => 'smtp.example.com',
        'port' => 25,
        'encryption' => 'none',
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
    ])->assertOk();

    expect(app(MailSettings::class)->refresh()->encryption)->toBe(MailEncryption::NONE);
});

it('rejects an encryption mode that is not one of the three', function (): void {
    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/mail', [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'starttls',
            'from_address' => 'panel@example.com',
            'from_name' => 'Convoy',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['encryption']);
});

it('requires the rest of the form once a host is given', function (): void {
    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/mail', ['host' => 'smtp.example.com'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['port', 'encryption', 'from_address', 'from_name']);
});

it('records the change without the password', function (): void {
    $this->actingAs($this->user)->putJson('/api/admin/settings/mail', [
        'host' => 'smtp.example.com',
        'port' => 587,
        'username' => 'postmaster',
        'password' => 'hunter2',
        'encryption' => 'tls',
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
    ]);

    $entry = AuditLog::query()
        ->where('event', '=', AuditEvent::ADMIN_SETTINGS_MAIL_UPDATED)
        ->sole();

    expect($entry->properties['host'])->toBe('smtp.example.com')
        ->and($entry->properties)->not->toHaveKey('password')
        ->and(json_encode($entry->properties))->not->toContain('hunter2')
        ->and($entry->subject_id)->toBeNull();
});

it('sends a test message to the acting admin by default', function (): void {
    Mail::fake();

    $this->actingAs($this->user)
        ->postJson('/api/admin/settings/mail/test', [
            'host' => 'smtp.example.com',
            'port' => 587,
            'username' => 'postmaster',
            'password' => 'hunter2',
            'encryption' => 'tls',
            'from_address' => 'panel@example.com',
            'from_name' => 'Convoy',
        ])
        ->assertOk()
        ->assertJsonPath('data.recipient', $this->user->email);

    Mail::assertSent(TestMailMessage::class);
});

it('tests the submitted settings without saving them', function (): void {
    Mail::fake();
    blankMailSettings();

    $this->actingAs($this->user)->postJson('/api/admin/settings/mail/test', [
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
        'recipient' => 'someone@example.com',
    ])->assertOk();

    // The whole point of the button is proving credentials before committing them.
    expect(app(MailSettings::class)->refresh()->isConfigured())->toBeFalse();
});

it('does not use the stored password for another host', function (): void {
    Mail::fake();
    $settings = app(MailSettings::class);
    $settings->host = 'smtp.example.com';
    $settings->password = 'hunter2';
    $settings->save();

    $body = [
        'host' => 'smtp.elsewhere.test', 'port' => 587, 'username' => 'mailer', 'encryption' => 'tls',
        'from_address' => 'noreply@example.com', 'from_name' => 'Example',
    ];

    $this->actingAs($this->user);
    $this->postJson('/api/admin/settings/mail/test', $body)->assertJsonValidationErrorFor('password');
    $this->putJson('/api/admin/settings/mail', $body)->assertJsonValidationErrorFor('password');
    expect(app(MailSettings::class)->refresh()->host)->toBe('smtp.example.com');

    $this->putJson('/api/admin/settings/mail', [...$body, 'password' => 'other'])->assertOk();
    $this->putJson('/api/admin/settings/mail', [...$body, 'host' => 'SMTP.elsewhere.test', 'port' => 465])->assertOk();
    expect(app(MailSettings::class)->refresh()->password)->toBe('other');
});

it('says in plain words why a test message was not sent', function (Throwable $failure, string $says): void {
    $this->mock(MailConfigurator::class, function ($mock) use ($failure): void {
        $mock->shouldReceive('buildTransportConfig')->andReturn([]);
        $mock->shouldReceive('sendTest')->andThrow($failure);
        $mock->shouldIgnoreMissing();
    });

    $this->actingAs($this->user)->postJson('/api/admin/settings/mail/test', [
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
    ])->assertUnprocessable()->assertJsonPath('message', $says);
})->with([
    'an unknown name' => [
        new TransportException('Connection could not be established with host "smtp.example.com:587": stream_socket_client(): php_network_getaddresses: getaddrinfo for smtp.example.com failed: Name or service not known'),
        'No server has the name smtp.example.com. Check the host.',
    ],
    'a closed port' => [
        new TransportException('Connection could not be established with host "smtp.example.com:587": stream_socket_client(): Unable to connect to smtp.example.com:587 (Connection refused)'),
        'smtp.example.com refused the connection on port 587. Check the port, and that the mail server accepts connections from the panel.',
    ],
    'the wrong encryption' => [
        new TransportException('Connection could not be established with host "ssl://smtp.example.com:587": stream_socket_client(): SSL operation failed with code 1. OpenSSL Error messages: error:0A00010B:SSL routines::wrong version number'),
        'smtp.example.com doesn\'t use this encryption on port 587. STARTTLS usually goes with port 587, implicit TLS with 465 and none with 25.',
    ],
    'a refused password' => [
        new TransportException('Failed to authenticate on SMTP server with username "mailer" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 Authentication failed".".'),
        'The mail server refused the username or password. It answered: 535 5.7.8 Authentication failed',
    ],
    'a refused sender' => [
        new UnexpectedResponseException('Expected response code "250" but got code "550", with message "550 5.7.1 Sender rejected".'),
        'The mail server refused the message. It answered: 550 5.7.1 Sender rejected',
    ],
]);

it('encrypts as the setting says, whatever the server offers', function (string $encryption, array $expected): void {
    $this->actingAs($this->user)->putJson('/api/admin/settings/mail', [
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => $encryption,
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
    ])->assertOk();

    $transport = Mail::mailer('smtp')->getSymfonyTransport();

    expect([$transport->getStream()->isTLS(), $transport->isAutoTls(), $transport->isTlsRequired()])->toBe($expected)
        ->and($transport->getStream()->getStreamOptions())->not->toHaveKey('ssl');
})->with([
    'STARTTLS or nothing' => ['tls', [false, true, true]],
    'from the first byte' => ['ssl', [true, true, true]],
    'never' => ['none', [false, false, false]],
]);

it('accepts a self-signed certificate if told to', function (): void {
    $form = [
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'from_address' => 'panel@example.com',
        'from_name' => 'Convoy',
    ];

    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/mail', [...$form, 'accept_self_signed_certificate' => true])
        ->assertOk()
        ->assertJsonPath('data.accept_self_signed_certificate', true);

    expect(Mail::mailer('smtp')->getSymfonyTransport()->getStream()->getStreamOptions()['ssl'])
        ->toBe(['verify_peer' => false, 'verify_peer_name' => false]);

    $this->putJson('/api/admin/settings/mail', $form)->assertJsonPath('data.accept_self_signed_certificate', false);
});

it('turns mail off without a port', function (): void {
    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/mail', ['host' => '', 'port' => null, 'encryption' => 'tls'])
        ->assertOk()
        ->assertJsonPath('data.host', '');
});

it('is closed to a non-admin', function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => false]))
        ->getJson('/api/admin/settings/mail')
        ->assertForbidden();
});
