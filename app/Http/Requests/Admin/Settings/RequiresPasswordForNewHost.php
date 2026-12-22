<?php

namespace App\Http\Requests\Admin\Settings;

use App\Settings\MailSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * The stored SMTP password is never shown, so it mustn't be handed over either: naming another
 * host and leaving the password out would have the panel sign in there with it.
 */
trait RequiresPasswordForNewHost
{
    protected function requirePasswordForNewHost(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->has('password')) {
            return;
        }

        $settings = app(MailSettings::class);
        $host = Str::lower(trim((string) $this->input('host')));

        if ($host !== '' && $settings->password !== '' && $host !== Str::lower(trim($settings->host))) {
            $validator->errors()->add(
                'password',
                __('The saved password is for another host. Enter the password for this one.'),
            );
        }
    }
}
