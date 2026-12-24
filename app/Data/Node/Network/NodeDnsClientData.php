<?php

namespace App\Data\Node\Network;

use Spatie\LaravelData\Data;

/** A server that can't look up names once it is kept off the node. */
class NodeDnsClientData extends Data
{
    public function __construct(
        public int $id,
        public string $uuid,
        public string $name,
        /**
         * The nameservers it has now that it would lose. Empty when its settings couldn't be read.
         *
         * @var list<string>
         */
        public array $nameservers,
        /** It has been given others and starts using them with its next start. */
        public bool $isRestartPending,
    ) {}
}
