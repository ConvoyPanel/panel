<?php

use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\SystemActor;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Settings\MailSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function (): void {
    $mail = app(MailSettings::class);
    $mail->host = 'smtp.example.com';
    $mail->from_address = 'panel@example.com';
    $mail->save();
});

it('prints a new password that works, and ends what the old one opened', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'owner@example.com']);
    $user->createToken('ci', ApiKeyType::ACCOUNT);

    expect(Artisan::call('users:reset-access', ['email' => ' Owner@Example.com ']))->toBe(0);
    preg_match('/^Password  (\S+)$/m', Artisan::output(), $printed);

    expect(Hash::check($printed[1], $user->refresh()->password))->toBeTrue()
        ->and(strlen($printed[1]))->toBe(20)
        ->and($user->apiKeys()->count())->toBe(0);

    $log = AuditLog::query()->forEvent(AuditEvent::ADMIN_USER_UPDATED)->sole();
    expect($log->subject->is($user))->toBeTrue()
        ->and($log->actor)->toBeInstanceOf(SystemActor::class)
        ->and($log->properties->all())->toMatchArray(['via' => 'cli', 'password_changed' => true]);

    Notification::assertSentTo($user, PasswordChanged::class);
});

it('turns off the second factor only when asked', function (): void {
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt('[]'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $password = $user->password;

    $this->artisan('users:reset-access', ['email' => $user->email])
        ->expectsOutputToContain('Add --disable-2fa if that is lost too')
        ->assertSuccessful();
    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull();

    $user->forceFill(['password' => $password])->save();
    $this->artisan('users:reset-access', ['email' => $user->email, '--keep-password' => true, '--disable-2fa' => true])
        ->assertSuccessful();
    expect($user->refresh()->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->password)->toBe($password);
});

it('makes the account a superadmin', function (): void {
    $user = User::factory()->create(['is_root_admin' => false]);

    $this->artisan('users:reset-access', ['email' => $user->email, '--admin' => true])->assertSuccessful();

    expect($user->refresh()->is_root_admin)->toBeTrue()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_USER_ROLE_CHANGED)->exists())->toBeTrue();
});

it('names the superadmins when the address is wrong', function (): void {
    User::factory()->create(['email' => 'boss@example.com', 'is_root_admin' => true]);

    $this->artisan('users:reset-access', ['email' => 'bos@example.com'])
        ->expectsOutputToContain('Superadmins: boss@example.com')
        ->assertFailed();
});

it('says when there is nothing to do', function (): void {
    $user = User::factory()->create();

    $this->artisan('users:reset-access', ['email' => $user->email, '--keep-password' => true])->assertFailed();
});

it('sends nothing about a password change on a panel without a mail server', function (): void {
    $mail = app(MailSettings::class);
    $mail->host = '';
    $mail->save();

    expect((new PasswordChanged)->via(User::factory()->create()))->toBe([]);
});
