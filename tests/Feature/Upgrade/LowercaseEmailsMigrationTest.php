<?php

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

function lowercaseEmailsMigration(): object
{
    return require database_path('migrations/2026_12_11_000002_store_emails_lowercase.php');
}

it('lowercases the emails of accounts, reset links and sign-in providers', function (): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['email' => 'Ada@Example.com']);
    DB::table('password_reset_tokens')->insert(['email' => 'Ada@Example.com', 'token' => 'x', 'created_at' => now()]);
    DB::table('oauth_connections')->insert([
        'user_id' => $user->id, 'provider' => 'google', 'provider_id' => '1', 'email' => 'Ada@Example.com',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    lowercaseEmailsMigration()->up();

    expect(DB::table('users')->where('id', $user->id)->value('email'))->toBe('ada@example.com')
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['ada@example.com'])
        ->and(DB::table('oauth_connections')->value('email'))->toBe('ada@example.com');
});

it('keeps one reset link where an address had one in each case', function (): void {
    DB::table('password_reset_tokens')->insert([
        ['email' => 'Ada@Example.com', 'token' => 'mixed', 'created_at' => now()],
        ['email' => 'ada@example.com', 'token' => 'lower', 'created_at' => now()],
    ]);

    lowercaseEmailsMigration()->up();

    expect(DB::table('password_reset_tokens')->pluck('token')->all())->toBe(['lower']);
});

it('stops, naming them, when two accounts share an address in different case', function (): void {
    // Data from before the migration, which the index it adds now refuses.
    DB::statement('DROP INDEX users_email_lower_unique');
    $first = User::factory()->create();
    $second = User::factory()->create();
    DB::table('users')->where('id', $first->id)->update(['email' => 'ada@example.com']);
    DB::table('users')->where('id', $second->id)->update(['email' => 'Ada@Example.com']);

    expect(fn () => lowercaseEmailsMigration()->up())
        ->toThrow(RuntimeException::class, "users {$first->id} (ada@example.com), {$second->id} (Ada@Example.com)");

    expect(DB::table('users')->where('id', $second->id)->value('email'))->toBe('Ada@Example.com');
});

it('refuses a second account in another case, even written around the app', function (): void {
    User::factory()->create(['email' => 'ada@example.com']);
    $other = User::factory()->create();

    expect(fn () => DB::table('users')->where('id', $other->id)->update(['email' => 'ADA@example.com']))
        ->toThrow(UniqueConstraintViolationException::class);
});
