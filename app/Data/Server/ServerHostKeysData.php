<?php

namespace App\Data\Server;

use App\Enums\Server\HostKeyReadFailure;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * A guest's SSH host keys, from the last time its agent could be read.
 *
 * `failure` is null when they were read just now. Otherwise it says what stopped this read, and
 * `keys` and `fetchedAt` are from the last read that worked: empty and null if none has.
 */
class ServerHostKeysData extends Data
{
    public function __construct(
        /*
         * ServerHostKeyData items. Not annotated as a data collection, which would wrap the
         * list in its own `data` key; the item type is declared for TypeScript instead, as
         * ServerStorageData does.
         */
        #[LiteralTypeScriptType('App.Data.Server.ServerHostKeyData[]')]
        public array $keys,
        public ?CarbonImmutable $fetchedAt,
        public ?HostKeyReadFailure $failure,
    ) {}
}
