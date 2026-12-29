<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\EmailChanged;
use App\Notifications\EmailConfirmation;
use App\Settings\AccountSettings;
use App\Settings\MailSettings;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    $this->user = User::factory()->create(['email' => 'old@example.com', 'locale' => 'de']);
    $this->withMail = function (string $host = 'smtp.example.com'): void {
        $mail = app(MailSettings::class);
        $mail->host = $host;
        $mail->save();
    };
    ($this->withMail)();
    $this->change = fn (array $payload) => $this->actingAs($this->user)
        ->withSession(confirmedSession())
        ->patchJson('/api/client/v1/account/email', $payload);
    /** The token in the link that was sent. */
    $this->token = function (): string {
        $link = null;
        Notification::assertSentOnDemand(EmailConfirmation::class, function (EmailConfirmation $mail, $channels, AnonymousNotifiable $to) use (&$link) {
            $link = $mail->toMail($to)->viewData['link'];

            return true;
        });

        return basename($link);
    };
    $this->open = function (string $token) {
        auth()->guard('web')->logout();

        return $this->postJson("/api/auth/email-confirmations/{$token}");
    };
});

it('keeps the old address until the link sent to the new one is opened', function (): void {
    ($this->change)(['email' => 'New@Example.com'])
        ->assertOk()
        ->assertJsonPath('data.email', 'old@example.com')
        ->assertJsonPath('data.pending_email', 'new@example.com')
        ->assertJsonPath('data.needs_email_confirmation', true);

    Notification::assertSentOnDemand(
        EmailConfirmation::class,
        fn ($mail, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'new@example.com' && $mail->locale === 'de',
    );
    Notification::assertSentOnDemandTimes(EmailChanged::class, 0);

    // The token isn't what the database has.
    $token = ($this->token)();
    expect($this->user->fresh()->pending_email_token)->toBe(hash('sha256', $token))
        ->and($this->user->fresh()->toArray())->not->toHaveKey('pending_email_token');

    ($this->open)($token)->assertOk()->assertJsonPath('data.email', 'new@example.com');

    expect($this->user->fresh())
        ->email->toBe('new@example.com')
        ->pending_email->toBeNull();
    Notification::assertSentOnDemand(
        EmailChanged::class,
        fn ($mail, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'old@example.com',
    );

    $entry = AuditLog::query()->forEvent(AuditEvent::ACCOUNT_PROFILE_UPDATED)->sole();
    expect($entry->properties['changed'])->toBe(['email'])
        ->and($entry->actor->is($this->user))->toBeTrue();

    // It works once.
    ($this->open)($token)->assertNotFound()->assertJsonPath('code', 'email_confirmation_invalid');
});

it('refuses a link that shouldn\'t work any more', function (Closure $since): void {
    ($this->change)(['email' => 'new@example.com'])->assertOk();
    $token = ($this->token)();

    $since($this->user->fresh());

    ($this->open)($token)->assertNotFound();
    expect($this->user->fresh()->email)->not->toBe('new@example.com');
})->with([
    'a day later' => fn () => test()->travel(25)->hours(),
    'after the password was set' => fn (User $user) => $user->update(['password' => 'Something-new-9']),
    'after an admin corrected the email' => fn (User $user) => $user->update(['email' => 'right@example.com']),
    'after the account was suspended' => fn (User $user) => $user->forceFill(['suspended_at' => now()])->save(),
    'after somebody else got the address' => fn () => User::factory()->create(['email' => 'new@example.com']),
    'after customers may not change it' => function (): void {
        $settings = app(AccountSettings::class);
        $settings->allow_email_change = false;
        $settings->save();
    },
]);

it('replaces a change that waits, and drops it when the account keeps its address', function (): void {
    ($this->change)(['email' => 'typo@example.com'])->assertOk();
    $first = ($this->token)();
    ($this->change)(['email' => 'new@example.com'])->assertJsonPath('data.pending_email', 'new@example.com');

    ($this->open)($first)->assertNotFound();

    ($this->change)(['email' => 'old@example.com'])->assertOk()->assertJsonPath('data.pending_email', null);
    expect($this->user->fresh()->pending_email_token)->toBeNull();
});

it('takes the address twice and at once when the panel can\'t send mail', function (): void {
    ($this->withMail)('');

    ($this->change)(['email' => 'new@example.com'])->assertJsonValidationErrors('email');
    ($this->change)(['email' => 'new@example.com', 'email_confirmation' => 'nwe@example.com'])->assertJsonValidationErrors('email');

    ($this->change)(['email' => 'new@example.com', 'email_confirmation' => 'new@example.com'])
        ->assertOk()
        ->assertJsonPath('data.email', 'new@example.com')
        ->assertJsonPath('data.pending_email', null)
        ->assertJsonPath('data.needs_email_confirmation', false);
});

it('says nothing about the account to an address that may be a stranger\'s', function (): void {
    $html = (new EmailConfirmation('new@example.com', 'abc', now()->addDay()))->toMail(new AnonymousNotifiable)->render();

    expect($html)
        ->toContain('/auth/confirm-email/abc')
        ->not->toContain('old@example.com')
        ->not->toContain($this->user->name);
});
