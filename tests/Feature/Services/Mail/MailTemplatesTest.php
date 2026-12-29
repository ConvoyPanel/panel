<?php

use App\Enums\Mail\MailEncryption;
use App\Models\Address;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Notifications\PasswordResetRequested;
use App\Notifications\ServerReady;
use App\Notifications\UserInvited;
use App\Services\Mail\TestMailMessage;
use App\Settings\AccountSettings;
use App\Settings\MailSettings;
use Illuminate\Support\Facades\Mail;

dataset('mail views', [
    'test', 'user-invited', 'password-changed', 'password-reset', 'server-ready',
    'server-addresses-changed', 'server-bandwidth', 'server-suspended', 'email-confirmation', 'email-changed',
]);

/**
 * These render the mail views for real.
 *
 * Every other mail test in the suite runs under `Mail::fake()`, which asserts
 * that something was queued and never touches the template — so a view with a
 * typo'd variable, or one deleted outright, passes all of them. Since the views
 * under resources/views/mail are build output from emails/, the thing most
 * likely to break them is a rebuild, and nothing else in the suite would notice.
 *
 * They assert on rendered content rather than markup: the design is reviewed by
 * looking at it, but "the link the recipient needs is present" is a fact a test
 * can hold onto across a redesign.
 */
it('renders the connection test with the settings it was given', function (): void {
    $html = (new TestMailMessage(
        fromAddress: 'convoy@example.com',
        fromName: 'Convoy',
        host: 'smtp.example.com',
        port: 465,
        encryption: MailEncryption::SSL,
    ))->render();

    expect($html)
        ->toContain('smtp.example.com')
        ->toContain('465')
        // The operator's word for the mode, not the stored backing value.
        ->toContain('Implicit TLS')
        ->not->toContain('ssl')
        ->toContain('convoy@example.com');
});

it('renders the invitation with a working link', function (): void {
    $user = User::factory()->create(['name' => 'Ada']);
    $link = 'https://convoy.test/auth/invite/deadbeef';

    $html = (new UserInvited($link, 3))->toMail($user)->render();

    expect($html)
        ->toContain("Hello \u{2068}Ada\u{2069},")
        ->toContain($link)
        ->toContain('3 days');
});

it('pluralises the invitation expiry', function (): void {
    $html = (new UserInvited('https://convoy.test/auth/invite/deadbeef', 1))
        ->toMail(User::factory()->create())
        ->render();

    expect($html)->toContain('1 day')->not->toContain('1 days');
});

it('renders the password notice with the address it was given', function (): void {
    $html = (new PasswordChanged('203.0.113.42'))
        ->toMail(User::factory()->create())
        ->render();

    expect($html)
        ->toContain('Requested from')
        ->toContain('203.0.113.42');
});

it('omits the address row when none was recorded', function (): void {
    // The @if blocks have to survive the Maizzle build as Blade.
    $html = (new PasswordChanged)
        ->toMail(User::factory()->create())
        ->render();

    // Phrased short enough to sit on one source line: the build preserves the
    // template's own line breaks inside a paragraph, so a longer assertion
    // would be matching against wrapping rather than against copy.
    expect($html)
        ->not->toContain('Requested from')
        ->toContain('The password on your account was just changed');
});

it('links to the password reset only when the account can use it', function (bool $resets, bool $passwordChanges): void {
    $mail = app(MailSettings::class);
    $mail->host = 'smtp.example.com';
    $mail->save();

    $settings = app(AccountSettings::class);
    $settings->allow_password_reset = $resets;
    $settings->allow_password_change = $passwordChanges;
    $settings->save();

    $html = (new PasswordChanged)->toMail(User::factory()->create())->render();
    $link = config('app.url').'/auth/forgot-password';

    $resets && $passwordChanges
        ? expect($html)->toContain($link)
        : expect($html)->not->toContain($link);
})->with([
    'resets on' => [true, true],
    'resets off' => [false, true],
    'password changes off' => [true, false],
]);

it('attaches the logo inline rather than linking to it', function (): void {
    $user = User::factory()->create();
    $message = (new UserInvited('https://convoy.test/auth/invite/deadbeef', 3))->toMail($user);

    $sent = Mail::mailer('array')->send(
        $message->view,
        $message->data(),
        fn ($mail) => $mail->to($user->email)->from('convoy@example.com')->subject('Invite'),
    );

    $raw = $sent->toString();

    expect(substr_count($raw, 'Content-Disposition: inline'))->toBe(2)
        ->and($raw)->toContain('multipart/related')
        ->and(quoted_printable_decode($raw))->toMatch('/<img src="cid:[^"]+"/');
});

it('leaves no unrendered Blade in any mail view', function (string $view): void {
    $source = file_get_contents(resource_path("views/mail/{$view}.blade.php"));

    // A build that mangled `{{ }}` into entities would still render, silently
    // printing the escaped expression at the recipient instead of the value.
    expect($source)
        ->not->toContain('&#123;&#123;')
        ->not->toContain('&lt;')
        // OKLCH and var() are what the token pipeline exists to remove; either
        // one reaching a view means the build regressed.
        ->not->toContain('oklch(')
        ->not->toContain('var(--');
})->with('mail views');

it('renders the reset link with the address it belongs to', function (): void {
    $user = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);

    $html = (new PasswordResetRequested('deadbeef'))->toMail($user)->render();

    // Escaped in the href and the fallback text alike, since both go through Blade's {{ }}.
    expect($html)
        ->toContain("Hello \u{2068}Ada\u{2069},")
        ->toContain('/auth/reset-password/deadbeef?email=ada%40example.com')
        ->toContain('60 minutes');
});

it('renders the server notice with where to reach it', function (): void {
    [$owner, , $server] = createServerModel();
    $address = Address::factory()->create(['server_id' => $server->id, 'ip' => '203.0.113.10']);
    $server->update([
        'name' => 'web-01',
        'hostname' => 'web-01.example.com',
        'primary_ipv4_address_id' => $address->id,
    ]);

    $html = (new ServerReady($server->fresh()))->toMail($owner)->render();

    expect($html)
        ->toContain("\u{2068}web-01\u{2069} has finished installing")
        ->toContain('IPv4 address')
        ->toContain('203.0.113.10')
        ->not->toContain('IPv6 address')
        ->toContain('web-01.example.com')
        ->toContain(config('app.url').'/servers/'.$server->uuid_short);
});

it('says who to sign in as and where to set a password', function (string $ostype, array $hardware, ?string $user): void {
    [$owner, , $server] = createServerModel();
    $image = installableImage();
    $image->update(['ostype' => $ostype, 'hardware' => $hardware]);
    $server->update(['image_definition_id' => $image->id]);

    $html = (new ServerReady($server->fresh()))->toMail($owner)->render();

    expect($html)->toContain('Set a new one on the server&#039;s Security page.')
        ->and(str_contains($html, '>User</td>'))->toBe($user !== null)
        ->and($html)->toContain($user ?? 'Hostname');
})->with([
    'the image names one' => ['l26', ['ciuser' => 'root'], 'root'],
    'Windows' => ['win11', [], 'Administrator'],
    'up to the distribution' => ['l26', [], null],
]);

it('leaves out the address rows a server does not have', function (): void {
    [$owner, , $server] = createServerModel();

    $html = (new ServerReady($server->fresh()))->toMail($owner)->render();

    expect($html)
        ->not->toContain('IPv4 address')
        ->not->toContain('IPv6 address')
        ->toContain('Hostname');
});

it('sends a plain text part with every sentence of the HTML one', function (string $view): void {
    $sentences = function (string $directory) use ($view) {
        $source = file_get_contents(resource_path("views/{$directory}/{$view}.blade.php"));
        // The preheader is a preview of what follows, and only HTML mail needs one.
        $source = preg_replace('/<div style="display:\s*none;?">.*?<\/div>/s', '', $source);
        preg_match_all("/__\\(('(?:[^'\\\\]|\\\\.)*')/", $source, $matches);

        return collect($matches[1])->unique()->sort()->values();
    };

    // The heading repeats the subject, and the last one goes with a button.
    $htmlOnly = [
        "'Your password was changed'", "'Reset your password'", "':server is ready'", "'Mail is working'",
        "'Set up your account'", "':server is suspended'", "'Confirm your new email'", "'Your email was changed'",
        "'If the button doesn\\'t work, paste this link into your browser:'",
    ];

    expect($sentences('mail')->diff($htmlOnly)->values()->all())->toBe($sentences('mail-text')->all());
})->with('mail views');

it('sends the link in the plain text part as it is', function (): void {
    $user = User::factory()->create(['name' => 'Ada & "Bob"', 'email' => 'ada@example.com']);
    $message = (new PasswordResetRequested('deadbeef'))->toMail($user);

    $sent = Mail::mailer('array')->send(
        $message->view,
        $message->data(),
        fn ($mail) => $mail->to($user->email)->from('convoy@example.com')->subject('Reset'),
    );

    expect($sent->getOriginalMessage()->getTextBody())
        ->toStartWith("Hello \u{2068}Ada & \"Bob\"\u{2069},\n\nSomeone asked")
        ->toContain('/auth/reset-password/deadbeef?email=ada%40example.com'."\n")
        ->and($sent->toString())->toContain('multipart/alternative');
});

it('isolates the names it prints, so an override in one stays inside it', function (): void {
    [$owner, , $server] = createServerModel();
    $owner->update(['name' => "Ada \u{2067}Lovelace"]);
    $server->update(['name' => "web-\u{202E}01"]);

    $message = (new ServerReady($server->fresh()))->toMail($owner->fresh());

    expect($message->subject)->toBe('web-01 is ready')
        ->and($message->render())
        ->toContain("\u{2068}web-\u{202E}01\u{2069} has finished installing")
        // An isolate already in the name would unbalance the wrapper, so it's dropped.
        ->toContain("Hello \u{2068}Ada Lovelace\u{2069},");
});
