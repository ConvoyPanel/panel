<?php

namespace App\Actions\Server;

use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Nodes\NodeQuorumService;
use App\Services\Provisioners\ProvisioningService;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Servers\GuestIdentityService;
use App\Traits\Actions\ManagesDeploymentLifecycle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use IPLib\Address\AddressInterface;

class RebuildServerAction
{
    use ManagesDeploymentLifecycle;

    public function __construct(
        private readonly BuildServerAction $buildServerAction,
        private readonly DeleteServerAction $deleteServerAction,
        private readonly ProvisioningService $provisioning,
        private readonly ProxmoxConfigClient $configClient,
        private readonly GuestIdentityService $identity,
        private readonly NodeQuorumService $quorum,
    ) {}

    /**
     * Everything that can be known to stop a rebuild halfway. Asks the node, and can flag the
     * server, so it goes before the transaction that starts the rebuild.
     *
     * @throws GuestIdentityException
     * @throws NoQuorumException
     * @throws RequestException
     * @throws ConnectionException when a server that would be deleted is on a node that is away
     */
    public function assertPossible(Server $server): void
    {
        if ($server->hasGuest()) {
            $this->identity->assertReplaceable($server);
        }

        // Proxmox would delete the guest and then not create the new one.
        $this->quorum->assertPresent($server->node);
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
    ): void {
        // The guest the old scripts were written for is about to be destroyed,
        // so they will never report. Their snippet comes off the node now
        // rather than when the timeout gives up on them.
        $this->provisioning->cancelOpenRuns($deployment->server, except: $deployment);

        // The new guest is made from the image, so what the owner set on this one has to be read
        // before it goes.
        $kept = $this->keptSettings($deployment->server);

        $jobs = Arr::flatten([
            $this->onStart($deployment),
            $this->deleteServerAction->getJobs($deployment),
            $this->buildServerAction->getJobs(
                $deployment,
                $accountPassword,
                $provisionerFields,
                $sshKeys ?? $kept['sshKeys'],
                $kept['nameservers'],
            ),
            $this->onComplete($deployment),
        ]);

        // The new disk gets new host keys, so the old ones would only mislead.
        $deployment->server->update([
            'lifecycle' => ServerLifecycle::INSTALLING,
            'host_keys' => null,
            'host_keys_fetched_at' => null,
        ]);

        // The guest whose settings weren't applied is about to be deleted.
        if ($deployment->server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE) {
            $deployment->server->clearFlag();
        }

        Bus::chain($jobs)
            ->catch($this->onFail($deployment))
            ->dispatch();
    }

    /**
     * The SSH keys and nameservers in the guest's cloud-init config, which only exist there.
     *
     * @return array{sshKeys: ?string, nameservers: list<string>}
     */
    private function keptSettings(Server $server): array
    {
        if (! $server->isReady()) {
            return ['sshKeys' => null, 'nameservers' => []];
        }

        try {
            $config = $this->configClient->setServer($server)->getConfig();
        } catch (RequestException|ConnectionException $e) {
            // The rebuild says what is wrong with the node or the guest better than this would.
            Log::warning('Could not read the SSH keys and nameservers to keep through a rebuild.', [
                'server_id' => $server->id,
                'message' => $e->getMessage(),
            ]);

            return ['sshKeys' => null, 'nameservers' => []];
        }

        return [
            'sshKeys' => $config->cloudinit->sshKeys,
            'nameservers' => $config->nameservers->map(fn (AddressInterface $address) => (string) $address)->all(),
        ];
    }
}
