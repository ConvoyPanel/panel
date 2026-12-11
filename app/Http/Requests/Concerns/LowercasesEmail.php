<?php

namespace App\Http\Requests\Concerns;

/**
 * Lowercases the email before validation.
 *
 * Emails are stored lowercase and Postgres compares text case-sensitively, so
 * the `unique` rule only catches `Eric@example.com` against an existing
 * `eric@example.com` when the input is lowercased first.
 */
trait LowercasesEmail
{
    protected function lowercaseEmail(): void
    {
        if (is_string($email = $this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($email))]);
        }
    }
}
