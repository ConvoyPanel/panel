<?php

namespace App\Data\Server;

use Spatie\LaravelData\Data;

class ServerSecuritySettingsData extends Data
{
    public function __construct(
        /** @var array<int, string> */
        public array $sshKeys,
        /**
         * The account the password and the SSH keys go to. Null when the image doesn't set one,
         * and its distribution's default user gets them.
         */
        public ?string $username,
    ) {}
}
