<?php

namespace App\Data\Server;

use Spatie\LaravelData\Data;

/**
 * The outcome of changing a server's SSH keys.
 */
class ServerSshKeysChangeData extends Data
{
    public function __construct(
        /**
         * Whether the keys that were taken off are gone from the guest. When false, they work
         * until someone removes them from its `authorized_keys`. Null when none was taken off.
         */
        public ?bool $isRemovedFromGuest,
        /**
         * Whether the running guest already accepts the keys that were added. When false, it does
         * after a restart. Null when none was added.
         */
        public ?bool $isAddedToGuest,
    ) {}
}
