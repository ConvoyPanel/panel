<?php

namespace App\Data\Node\Storage;

use App\Data\Cluster\StorageResourceData;
use App\Enums\Node\Storage\StorageContentType;
use Spatie\LaravelData\Data;

use function max;

class StorageData extends Data
{
    public function __construct(
        public string $name,
        public int $used,
        public int $free,
        public int $total,
        public bool $enabled,
        public bool $online,
        public bool $isSharable,
        public bool $storesKvm,
        public bool $storesLxc,
        public bool $storesLxcTemplates,
        public bool $storesBackups,
        public bool $storesIso,
        public bool $storesSnippets,
        public bool $storesImport,
        /** PVE's own content list, verbatim -- the fact the flags above derive from. */
        public ?string $content,
        /** The plugin behind it: `lvmthin`, `zfspool`, `pbs`. */
        public ?string $type = null,
    ) {}

    /** A row of `/cluster/resources`, which lists only the enabled storages. */
    public static function fromResource(StorageResourceData $storage): self
    {
        return self::fromRaw([
            'storage' => $storage->name,
            'used' => $storage->used,
            'avail' => max(0, $storage->total - $storage->used),
            'total' => $storage->total,
            'enabled' => true,
            'active' => $storage->status === 'available',
            'shared' => $storage->shared,
            'content' => $storage->content,
        ]);
    }

    public static function fromRaw(array $raw): self
    {
        // One parser for PVE's content list, shared with the poll that records
        // the same flags. It used to be a substring test done here by hand, and
        // it looked for `templates` -- a token PVE does not emit, so no storage
        // ever came back able to hold an LXC template.
        $flags = StorageContentType::flagsFor($raw['content'] ?? null);

        return new self(
            name              : $raw['storage'],
            used              : $raw['used'],
            free              : $raw['avail'],
            total             : $raw['total'],
            enabled           : $raw['enabled'],
            online            : $raw['active'],
            isSharable        : $raw['shared'],
            storesKvm         : $flags['stores_kvm'],
            storesLxc         : $flags['stores_lxc'],
            storesLxcTemplates: $flags['stores_lxc_templates'],
            storesBackups     : $flags['stores_backups'],
            storesIso         : $flags['stores_iso'],
            storesSnippets    : $flags['stores_snippets'],
            storesImport      : $flags['stores_import'],
            content           : $raw['content'] ?? null,
            type              : $raw['type'] ?? null,
        );
    }
}
