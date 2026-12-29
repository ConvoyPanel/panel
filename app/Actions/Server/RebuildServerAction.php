<?php

namespace App\Actions\Server;

use App\Data\Server\ErasedDiskData;
use App\Data\Server\KeptGuestSettings;
use App\Data\Server\Proxmox\Config\DiskData;
use App\Data\Server\RebuildPreviewData;
use App\Enums\Server\Disk\DiskMediaType;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\CompleteDeploymentJob;
use App\Jobs\Server\ReplaceImageJob;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Services\Nodes\NodeQuorumService;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\ServerImageService;
use App\Traits\Actions\ManagesDeploymentLifecycle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use IPLib\Address\AddressInterface;

class RebuildServerAction
{
    use ManagesDeploymentLifecycle;

    public function __construct(
        private readonly BuildServerAction $buildServerAction,
        private readonly DeleteServerAction $deleteServerAction,
        private readonly ServerImageService $images,
        private readonly ProxmoxConfigClient $configClient,
        private readonly GuestIdentityService $identity,
        private readonly NodeQuorumService $quorum,
    ) {}

    /**
     * Whether the server is in a state in which an operating system can be put on it.
     *
     * @throws RefusedException while it is being installed
     * @throws ServerUnavailableException while something else is done to it
     */
    public function assertAvailable(Server $server): void
    {
        if ($server->lifecycle === ServerLifecycle::INSTALLING) {
            $image = $server->deployments()->latest('id')->first()?->imageDefinition?->name;

            throw RefusedException::conflict('server_busy', $image === null
                ? __('An operating system is already being installed on this server.')
                : __(':image is already being installed on this server.', ['image' => $image]));
        }

        if (! in_array($server->lifecycle, [
            ServerLifecycle::READY,
            ServerLifecycle::DEFERRED_OS_SELECTION,
            ServerLifecycle::INSTALL_FAILED,
        ], true)) {
            throw new ServerUnavailableException($server);
        }
    }

    /**
     * Everything that can be known to stop a rebuild halfway, and what the old guest leaves to
     * the new one. Asks the node, and can flag the server, so it goes before the transaction that
     * starts the rebuild.
     *
     * @throws RefusedException
     * @throws ServerUnavailableException
     * @throws GuestIdentityException
     * @throws NoQuorumException
     * @throws RequestException
     * @throws ConnectionException when a server that would be deleted is on a node that is away
     */
    public function prepare(Server $server): KeptGuestSettings
    {
        $this->assertAvailable($server);

        if ($server->mayHaveGuest()) {
            $this->identity->assertReplaceable($server);
        }

        // Proxmox would delete the guest and then not create the new one.
        $this->quorum->assertPresent($server->node);

        return $this->keptSettings($server);
    }

    /**
     * What a rebuild erases. The guest is deleted with every disk it has, so a disk that somebody
     * added in Proxmox goes as well, and the guest's own config is what counts. The panel's record
     * stands in for it while the node doesn't answer.
     *
     * @throws RefusedException
     * @throws ServerUnavailableException when there is nothing to rebuild right now
     */
    public function preview(Server $server): RebuildPreviewData
    {
        $this->assertAvailable($server);

        if (! $server->mayHaveGuest()) {
            return RebuildPreviewData::of(collect());
        }

        $primary = $server->disks()->where('is_primary', true)->value('interface');

        try {
            $config = $this->configClient->setServer($server)->getConfig();
            $primary ??= $config->bootOrder->first()?->interface->value;

            $disks = $config->disks
                ->filter(fn (DiskData $disk): bool => $disk->diskMediaType === DiskMediaType::DISK && $disk->size > 0)
                ->map(fn (DiskData $disk): ErasedDiskData => new ErasedDiskData($disk->size, $disk->interface->value === $primary));
        } catch (RequestException|ConnectionException) {
            $disks = $server->disks()->orderBy('disk_index')->get()
                ->map(fn (ServerDisk $disk): ErasedDiskData => new ErasedDiskData((int) $disk->size, $disk->is_primary));
        }

        return RebuildPreviewData::of($disks);
    }

    /**
     * @param  array<string, string|null>  $provisionerFields  by field key
     * @param  ?string  $sshKeys  Newline-separated public keys. Null keeps the ones the server has.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function execute(
        Deployment $deployment,
        ?string $accountPassword,
        array $provisionerFields = [],
        ?string $sshKeys = null,
        KeptGuestSettings $kept = new KeptGuestSettings,
    ): void {
        $server = $deployment->server;
        $replacesGuest = $server->mayHaveGuest();

        // Before the guest: a download that fails then leaves the server as it was.
        $jobs = $this->buildServerAction->getFetchJobs($deployment);

        if ($replacesGuest) {
            array_push($jobs, ...$this->deleteServerAction->getJobs($deployment));
            $jobs[] = new ReplaceImageJob($deployment);
        } else {
            $this->images->replace($deployment);
        }

        array_push($jobs, ...$this->buildServerAction->getInstallJobs(
            $deployment,
            $accountPassword,
            $provisionerFields,
            $sshKeys ?? $kept->sshKeys,
            $kept->nameservers,
        ));

        $jobs[] = new CompleteDeploymentJob($deployment);

        $server->update(['lifecycle' => ServerLifecycle::INSTALLING]);
        $deployment->begin();

        Bus::chain($jobs)
            ->catch($this->onFail($deployment))
            ->dispatch();
    }

    /**
     * The SSH keys and nameservers in the guest's cloud-init config, which only exist there.
     */
    private function keptSettings(Server $server): KeptGuestSettings
    {
        if (! $server->isReady()) {
            return new KeptGuestSettings;
        }

        try {
            $config = $this->configClient->setServer($server)->getConfig();
        } catch (RequestException|ConnectionException $e) {
            // The rebuild says what is wrong with the node or the guest better than this would.
            Log::warning('Could not read the SSH keys and nameservers to keep through a rebuild.', [
                'server_id' => $server->id,
                'message' => $e->getMessage(),
            ]);

            return new KeptGuestSettings;
        }

        return new KeptGuestSettings(
            sshKeys: $config->cloudinit->sshKeys,
            nameservers: $config->nameservers->map(fn (AddressInterface $address): string => (string) $address)->values()->all(),
        );
    }
}
