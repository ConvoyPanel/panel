<?php

use App\Console\Commands\Maintenance\CheckDatabaseCommand;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

function anotherKey(): Encrypter
{
    return new Encrypter(random_bytes(32), config('app.cipher'));
}

/** Runs the rest of the test with another APP_KEY. */
function changeAppKey(): void
{
    app()->instance('encrypter', $encrypter = anotherKey());
    app()->instance(Illuminate\Contracts\Encryption\Encrypter::class, $encrypter);
    Crypt::clearResolvedInstance('encrypter');
}

it('passes on a new panel and remembers its key', function (): void {
    $this->artisan('maintenance:check-database')->assertSuccessful();
    $this->artisan('maintenance:check-database')->assertSuccessful();

    expect(DB::table('settings')->where('group', 'install')->count())->toBe(1);
});

it('refuses another APP_KEY once the panel has one', function (): void {
    $this->artisan('maintenance:check-database')->assertSuccessful();

    changeAppKey();

    $this->artisan('maintenance:check-database')
        ->expectsOutputToContain('APP_KEY in .env isn\'t the one this database was encrypted with')
        ->assertExitCode(CheckDatabaseCommand::OTHER_KEY);
});

it('goes by the secrets in a database from before the check', function (): void {
    $secret = fn (Encrypter $encrypter) => $encrypter->encrypt('secret', serialize: false);
    $user = User::factory()->create();

    $user->forceFill(['two_factor_secret' => $secret(anotherKey())])->save();
    $this->artisan('maintenance:check-database')->assertExitCode(CheckDatabaseCommand::OTHER_KEY);

    // One it can read means the panel has been running with this key.
    User::factory()->create()->forceFill(['two_factor_secret' => $secret(app('encrypter'))])->save();
    $this->artisan('maintenance:check-database')->assertSuccessful();
});

it('refuses a database a newer release has migrated, but not one with an old release\'s migrations', function (): void {
    DB::table('migrations')->insert(['migration' => '2024_01_01_000000_dropped_since', 'batch' => 1]);
    $this->artisan('maintenance:check-database')->assertSuccessful();

    DB::table('migrations')->insert(['migration' => '2099_01_01_000000_from_the_future', 'batch' => 1]);
    $this->artisan('maintenance:check-database')
        ->expectsOutputToContain('from a newer release than Convoy')
        ->assertExitCode(CheckDatabaseCommand::NEWER);
    $this->artisan('maintenance:check-database', ['--key-only' => true])->assertSuccessful();
});
