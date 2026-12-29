<?php

namespace App\Services\ISOs;

use App\Enums\Node\Storage\StorageContentType;
use App\Models\ISO;
use App\Models\Node;
use App\Services\Images\ImageSourceResolver;
use App\Services\Proxmox\Node\ProxmoxStorageClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage as Filesystem;

/**
 * The ISO library: what the panel offers, not what any node holds.
 *
 * Adding an ISO is now a panel-level act with no node in it -- the operator
 * gives a URL or uploads a file, and that is the whole operation. Getting it
 * onto a node is {@see ISOResidencyService}, and it happens when someone mounts
 * it.
 */
class ISOService
{
    public function __construct(
        private ProxmoxStorageClient $client,
        private ImageSourceResolver $resolver,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): ISO
    {
        // Null is a link nobody could measure, which the library stores as 0.
        $attributes['size'] ??= 0;

        return ISO::create($attributes);
    }

    /** Whether an uploaded file is there to be added to the library. */
    public function hasUpload(string $path): bool
    {
        return Filesystem::disk($this->resolver->diskName())->exists($path);
    }

    /**
     * Remove an ISO from the library, and the file if the panel was hosting it.
     *
     * The file stays while another ISO uses it, since two uploads of the same disc share one, and
     * so does anything that isn't an uploaded ISO: `path` used to be free text, and an entry from
     * then can name an image's disk.
     *
     * Copies already sitting on nodes are deliberately left alone. Deleting
     * them would mean reaching into every node the panel knows about, some of
     * which will be unreachable, to reclaim space PVE already treats as a cache
     * -- and a half-completed sweep is worse than none. They are ordinary ISO
     * files an operator can prune from Proxmox.
     */
    public function delete(ISO $iso): void
    {
        $path = (string) $iso->path;

        $iso->delete();

        if (ISO::isUploadPath($path) && ISO::query()->where('path', $path)->doesntExist()) {
            Filesystem::disk($this->resolver->diskName())->delete($path);
        }
    }

    /**
     * Deletes uploads nobody added to the library since `$before`. No screen lists them, so the
     * panel would keep them until its disk was full.
     */
    public function pruneUploads(CarbonInterface $before): int
    {
        $disk = Filesystem::disk($this->resolver->diskName());

        $stale = collect($disk->files())
            ->filter(fn (string $path): bool => ISO::isUploadPath($path) && $disk->lastModified($path) < $before->getTimestamp());

        $unused = $stale->diff(ISO::query()->whereIn('path', $stale)->pluck('path'));

        $disk->delete($unused->all());

        return $unused->count();
    }

    /**
     * File names already on a node's ISO storage.
     *
     * Used by the admin UI to offer ISOs a node happens to hold, so an operator
     * who uploaded one to Proxmox by hand can register it without re-uploading.
     *
     * @return array<int, string>
     */
    public function fileNamesOn(Node $node): array
    {
        $storage = $node->isoStorage();

        if (is_null($storage)) {
            return [];
        }

        return $this->client->setNode($node)->getFileNames(
            StorageContentType::ISO,
            $storage->name,
        );
    }
}
