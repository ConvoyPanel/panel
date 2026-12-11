<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('creates a non-admin user when the admin option is false', function () {
    $this->artisan('users:create', [
        '--email' => 'cli@example.com',
        '--name' => 'CLI User',
        '--password' => 'Password1!',
        '--admin' => 'false',
    ])->assertSuccessful();

    $user = User::where('email', 'cli@example.com')->firstOrFail();

    expect($user->is_root_admin)->toBeFalse()
        ->and(Hash::check('Password1!', $user->password))->toBeTrue();
});

it('rejects invalid admin option values', function () {
    $this->artisan('users:create', [
        '--email' => 'invalid-admin@example.com',
        '--name' => 'Invalid Admin',
        '--password' => 'Password1!',
        '--admin' => 'not-a-boolean',
    ])->assertFailed();

    expect(User::where('email', 'invalid-admin@example.com')->exists())->toBeFalse();
});

it('stores the email lowercase', function () {
    $this->artisan('users:create', [
        '--email' => 'CLI@Example.com',
        '--name' => 'CLI User',
        '--password' => 'Password1!',
        '--admin' => 'false',
    ])->assertSuccessful();

    expect(User::where('email', 'cli@example.com')->exists())->toBeTrue();
});

it('refuses an email another account has in another case', function () {
    User::factory()->create(['email' => 'cli@example.com']);

    $this->artisan('users:create', [
        '--email' => 'CLI@example.com',
        '--name' => 'CLI User',
        '--password' => 'Password1!',
        '--admin' => 'false',
    ])->assertFailed();

    expect(User::query()->count())->toBe(1);
});

it('asks whether the user is an administrator, answering no by default', function () {
    $this->artisan('users:create', [
        '--email' => 'prompted@example.com',
        '--name' => 'Prompted',
        '--password' => 'Password1!',
    ])
        ->expectsConfirmation('Is this user an administrator?')
        ->assertSuccessful();

    expect(User::where('email', 'prompted@example.com')->firstOrFail()->is_root_admin)->toBeFalse();
});

/*
 * With no terminal, an unanswered admin question took its default, and every other prompt
 * failed with a bare "Required.". The command names what's missing instead.
 */
it('names the options it needs when there is no terminal to ask in', function () {
    $this->artisan('users:create', [
        '--email' => 'piped@example.com',
        '--password' => 'Password1!',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('pass --name and --admin, or run this in a terminal')
        ->assertFailed();

    expect(User::where('email', 'piped@example.com')->exists())->toBeFalse();
});

it('creates the user with no terminal when every option is given', function () {
    $this->artisan('users:create', [
        '--email' => 'piped@example.com',
        '--name' => 'Piped',
        '--password' => 'Password1!',
        '--admin' => 'true',
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect(User::where('email', 'piped@example.com')->firstOrFail()->is_root_admin)->toBeTrue();
});
