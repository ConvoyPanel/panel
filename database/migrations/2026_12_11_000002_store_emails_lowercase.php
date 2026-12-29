<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Emails are stored lowercase from here on. Postgres compares text
 * case-sensitively, so `Ada@example.com` could neither sign in as
 * `ada@example.com` nor be refused as a second account for the same mailbox.
 *
 * Accounts whose addresses differ only by case stop the migration with each
 * named: they may belong to one person or two, and only an operator can say
 * which one keeps the address.
 */
return new class extends Migration
{
    public function up(): void
    {
        $clashes = DB::table('users')
            ->selectRaw('lower(email) AS address, string_agg(id::text || \' (\' || email || \')\', \', \' ORDER BY id) AS accounts')
            ->groupByRaw('lower(email)')
            ->havingRaw('count(*) > 1')
            ->orderByRaw('lower(email)')
            ->get();

        if ($clashes->isNotEmpty()) {
            throw new RuntimeException(
                'These accounts have the same email address in different case: '
                .$clashes->map(fn ($clash): string => "users {$clash->accounts}")->implode('; ')
                .'. Change the email address of all but one of each, then run the migrations again.'
            );
        }

        DB::statement('UPDATE users SET email = lower(email) WHERE email <> lower(email)');

        // A reset link already sent keeps working. Where the address has a token in both cases,
        // the broker would read either one, so only the lowercase one is kept.
        DB::statement(<<<'SQL'
            DELETE FROM password_reset_tokens AS mixed
            WHERE mixed.email <> lower(mixed.email)
              AND EXISTS (SELECT 1 FROM password_reset_tokens AS lower_case WHERE lower_case.email = lower(mixed.email))
            SQL);
        DB::statement('UPDATE password_reset_tokens SET email = lower(email) WHERE email <> lower(email)');

        DB::statement('UPDATE oauth_connections SET email = lower(email) WHERE email <> lower(email)');

        // The app lowercases every address it saves. This keeps two accounts from differing only
        // by case even when something writes around it, such as a query-builder update.
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS users_email_lower_unique ON users (lower(email))');
    }

    public function down(): void
    {
        // The case each address was typed in isn't kept.
        DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');
    }
};
