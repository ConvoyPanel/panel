<?php

namespace App\Services\ISOs;

use App\Data\Helpers\ChecksumData;
use App\Enums\Helpers\ChecksumAlgorithm;
use App\Enums\Node\Storage\StorageContentType;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Outbound\BadRedirectException;
use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Storage;
use App\Services\Images\ImageSourceResolver;
use App\Services\Proxmox\Node\ProxmoxStorageClient;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Support\Outbound\RedirectFollower;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Storage as Filesystem;

/**
 * Gets an ISO onto the node that is about to mount it.
 *
 * The library says an ISO exists; this makes it exist *here*. Splitting the two
 * is what removes placement from the admin's job: adding an ISO no longer means
 * choosing which nodes get it, and a node added next month is not missing
 * anything. The transfer happens once per node, the first time someone mounts
 * it there.
 *
 * Proxmox does the downloading and, when the library has a hash, the verifying
 * -- so several gigabytes never pass through the panel and a substituted file
 * is the node's refusal rather than the panel's problem.
 */
class ISOResidencyService
{
    /** Smaller than this it holds no file system. */
    private const MIN_BYTES = 64 * 1024;

    /** Larger than this it is no web page, and may be an ISO somebody else put there. */
    private const MAX_PAGE_BYTES = 1024 * 1024;

    public function __construct(
        private ProxmoxStorageClient $client,
        private ImageSourceResolver $resolver,
        private ProxmoxTaskWatcher $tasks,
        private RedirectFollower $redirects,
    ) {}

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function isResident(Node $node, ISO $iso): bool
    {
        $size = $this->sizeOn($node, $iso);

        return $size !== null && $this->canBeISO($size, $iso);
    }

    /**
     * Start the download if this node does not have the file yet.
     *
     * @return ?string Task UPID, or null when the node already has it
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function ensureResident(Node $node, ISO $iso): ?string
    {
        if ($this->isResident($node, $iso)) {
            return null;
        }

        $link = $this->urlFor($iso);

        // Proxmox doesn't download over a file it has.
        $this->removeBrokenCopy($node, $iso);

        return $this->client->setNode($node)->download(
            contentType: StorageContentType::ISO,
            storage: $this->storageFor($node)->name,
            fileName: $iso->file_name,
            link: $link,
            checksumData: filled($iso->sha256)
                ? new ChecksumData(checksum: $iso->sha256, algorithm: ChecksumAlgorithm::SHA256)
                : null,
        );
    }

    /**
     * Deletes what the node has under the ISO's name when that can't be the ISO.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function removeBrokenCopy(Node $node, ISO $iso): void
    {
        $size = $this->sizeOn($node, $iso);

        if ($size === null || $this->canBeISO($size, $iso)) {
            return;
        }

        $upid = $this->client->setNode($node)->deleteFile(
            StorageContentType::ISO,
            $this->storageFor($node)->name,
            $iso->file_name,
        );

        is_string($upid) && $this->tasks->await($node, $upid);
    }

    /** The size of the node's copy, or null when it has none. */
    private function sizeOn(Node $node, ISO $iso): ?int
    {
        return $this->client->setNode($node)->getFileSizes(
            StorageContentType::ISO,
            $this->storageFor($node)->name,
        )->get($iso->file_name);
    }

    /**
     * Whether a copy of this size can be the ISO. A link that has expired often answers with a
     * page that says so, which Proxmox saves under the ISO's name.
     */
    private function canBeISO(int $size, ISO $iso): bool
    {
        return $size > self::MAX_PAGE_BYTES
            || ($size >= self::MIN_BYTES && $size * 2 >= (int) $iso->size);
    }

    /**
     * The volume string a mounted copy takes on this node.
     */
    public function volume(Node $node, ISO $iso): string
    {
        return sprintf(
            '%s:%s/%s',
            $this->storageFor($node)->name,
            StorageContentType::ISO->toProxmoxString(),
            $iso->file_name,
        );
    }

    /**
     * What a link the operator gave us ends at, or a signed one for a file we host.
     */
    private function urlFor(ISO $iso): string
    {
        if (! $iso->isHosted()) {
            return $this->finalUrl($iso->url ?? throw RefusedException::conflict(
                'iso_source_missing',
                __('This ISO has neither a URL nor an uploaded file.'),
            ));
        }

        return Filesystem::disk($this->resolver->diskName())->temporaryUrl(
            (string) $iso->path,
            now()->addMinutes((int) config('convoy.artifacts.url_ttl_minutes', 120)),
        );
    }

    private function finalUrl(string $url): string
    {
        try {
            return $this->redirects->follow($url);
        } catch (BadRedirectException|BlockedDestinationException|UnresolvedHostException $e) {
            throw RefusedException::conflict('iso_link_refused', __("The ISO's link can't be used: :reason", ['reason' => $e->getMessage()]), $e)
                ->forCustomers(__("This ISO can't be copied to the server's node."));
        }
    }

    private function storageFor(Node $node): Storage
    {
        return $node->isoStorage() ?? throw RefusedException::conflict(
            'no_iso_storage',
            __('No storage on :node accepts ISOs.', ['node' => $node->name]),
        )->forCustomers(__("The server's node has no storage for ISOs."));
    }
}
