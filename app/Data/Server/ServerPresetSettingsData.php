<?php

namespace App\Data\Server;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

/**
 * What a preset fills in: the body of a new server, or a part of it, by the same names and in the
 * same units. Null leaves a field to whoever applies the preset.
 *
 * Without a name, hostname, VMID, owner or password. The first four are what makes a server that
 * server, and a password doesn't belong in something to share.
 */
#[MapInputName(SnakeCaseMapper::class)]
class ServerPresetSettingsData extends Data
{
    public function __construct(
        /**
         * Node-scoped choices only mean anything alongside the node they were
         * made on, so the request refuses a storage, interface or extra disk
         * without a node — see ServerPresetRequest.
         */
        public ?int $nodeId = null,
        /**
         * Instead of a node: the tags a node must carry, every one of them, for
         * the panel to place the server there. An empty list is any node.
         *
         * @var list<string>|null
         */
        public ?array $nodeTags = null,
        /**
         * The server's own tags.
         *
         * @var list<string>|null
         */
        public ?array $tags = null,
        public ?int $storageId = null,
        public ?ServerPresetLimitsData $limits = null,
        public ?bool $deferredOsSelection = null,
        /**
         * The image's group, which the form needs to repopulate its image
         * picker — the picker lists by group, so restoring the image alone
         * would leave it showing an empty list next to a chosen OS.
         */
        public ?string $imageGroupUuid = null,
        public ?string $imageUuid = null,
        public ?bool $shouldStartOnCompletion = null,
    ) {}
}
