<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

it('creates a non-admin user when the admin option is false', function (): void {
    $this->artisan('users:create', [
        '--email' => 'cli@example.com',
        '--name' => 'CLI User',
        '--password' => 'correct horse battery',
        '--admin' => 'false',
    ])->assertSuccessful();

    $user = User::where('email', 'cli@example.com')->firstOrFail();

    expect($user->is_root_admin)->toBeFalse()
        ->and(Hash::check('correct horse battery', $user->password))->toBeTrue();
});

it('rejects invalid admin option values', function (): void {
    $this->artisan('users:create', [
        '--email' => 'invalid-admin@example.com',
        '--name' => 'Invalid Admin',
        '--password' => 'correct horse battery',
        '--admin' => 'not-a-boolean',
    ])->assertFailed();

    expect(User::where('email', 'invalid-admin@example.com')->exists())->toBeFalse();
});

it('stores the email lowercase', function (): void {
    $this->artisan('users:create', [
        '--email' => 'CLI@Example.com',
        '--name' => 'CLI User',
        '--password' => 'correct horse battery',
        '--admin' => 'false',
    ])->assertSuccessful();

    expect(User::where('email', 'cli@example.com')->exists())->toBeTrue();
});

it('refuses an email another account has in another case', function (): void {
    User::factory()->create(['email' => 'cli@example.com']);

    $this->artisan('users:create', [
        '--email' => 'CLI@example.com',
        '--name' => 'CLI User',
        '--password' => 'correct horse battery',
        '--admin' => 'false',
    ])->assertFailed();

    expect(User::query()->count())->toBe(1);
});

it('asks whether the user is an administrator, answering no by default', function (): void {
    $this->artisan('users:create', [
        '--email' => 'prompted@example.com',
        '--name' => 'Prompted',
        '--password' => 'correct horse battery',
    ])
        ->expectsConfirmation('Is this user an administrator?')
        ->assertSuccessful();

    expect(User::where('email', 'prompted@example.com')->firstOrFail()->is_root_admin)->toBeFalse();
});

/*
 * With no terminal, an unanswered admin question took its default, and every other prompt
 * failed with a bare "Required.". The command names what's missing instead.
 */
it('names the options it needs when there is no terminal to ask in', function (): void {
    $this->artisan('users:create', [
        '--email' => 'piped@example.com',
        '--password' => 'correct horse battery',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('pass --name and --admin, or run this in a terminal')
        ->assertFailed();

    expect(User::where('email', 'piped@example.com')->exists())->toBeFalse();
});

it('creates the user with no terminal when every option is given', function (): void {
    $this->artisan('users:create', [
        '--email' => 'piped@example.com',
        '--name' => 'Piped',
        '--password' => 'correct horse battery',
        '--admin' => 'true',
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect(User::where('email', 'piped@example.com')->firstOrFail()->is_root_admin)->toBeTrue();
});

it('holds a password to the panel\'s own rules', function (): void {
    $this->artisan('users:create', [
        '--email' => 'short@example.com',
        '--name' => 'Short',
        '--password' => 'short',
        '--admin' => 'false',
    ])
        ->expectsOutputToContain('at least 12 characters')
        ->assertFailed();

    expect(User::where('email', 'short@example.com')->exists())->toBeFalse();
});

it('makes up a password when none is given, and prints it', function (): void {
    Artisan::call('users:create', [
        '--email' => 'generated@example.com',
        '--name' => 'Generated',
        '--admin' => 'false',
        '--no-interaction' => true,
    ]);
    preg_match('/Password\s*\|\s*(\S+)/', Artisan::output(), $printed);

    expect(Hash::check($printed[1], User::where('email', 'generated@example.com')->firstOrFail()->password))->toBeTrue();
});
