<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/** What a server uses when neither its pool nor its node sets nameservers. */
class NameserverSettings extends Settings
{
    /** @var list<string> */
    public array $ipv4 = ['1.1.1.1', '9.9.9.9'];

    /** @var list<string> */
    public array $ipv6 = ['2606:4700:4700::1111', '2620:fe::fe'];

    public static function group(): string
    {
        return 'nameservers';
    }
}
