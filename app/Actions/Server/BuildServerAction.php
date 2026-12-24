<?php

namespace App\Actions\Server;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\CompleteDeploymentJob;
use App\Jobs\Server\ConfigureVmJob;
use App\Jobs\Server\FetchImageJob;
use App\Jobs\Server\ImportVmJob;
use App\Jobs\Server\PrepareProvisionersJob;
use App\Jobs\Server\PrepareWindowsGuestJob;
use App\Jobs\Server\SendPowerCommandJob;
use App\Jobs\Server\UpdatePasswordJob;
use App\Jobs\Server\UpdateSshKeysJob;
use App\Models\Deployment;
use App\Services\Images\OsProfiles;
use App\Traits\Actions\ManagesDeploymentLifecycle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;

class BuildServerAction
{
    use ManagesDeploymentLifecycle;

    /**
     * @param  array<string, string|null>  $provisionerFields  by field key
     * @param  ?string  $sshKeys  Newline-separated public keys, the shape cloud-init's `sshkeys` takes.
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
        $jobs = [
            ...$this->getJobs($deployment, $accountPassword, $provisionerFields, $sshKeys),
            new CompleteDeploymentJob($deployment, notifiesOwner: true),
        ];

        $deployment->server->update(['lifecycle' => ServerLifecycle::INSTALLING]);
        $deployment->begin();

        Bus::chain($jobs)
            ->catch($this->onFail($deployment))
            ->dispatch();
    }

    /**
     * @param  array<string, string|null>  $provisionerFields  by field key
     * @param  ?string  $sshKeys  Newline-separated public keys, the shape cloud-init's `sshkeys` takes.
     * @param  list<string>  $nameservers  The guest's own, or none for its pool's or node's.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getJobs(
        Deployment $deployment,
        ?string $accountPassword,
        array $provisionerFields = [],
        ?string $sshKeys = null,
        array $nameservers = [],
    ): array {
        return [
            ...$this->getFetchJobs($deployment),
            ...$this->getInstallJobs($deployment, $accountPassword, $provisionerFields, $sshKeys, $nameservers),
        ];
    }

    /**
     * Puts the image on the node. Nothing here touches the server's guest, so a rebuild does it
     * before it deletes the old one.
     *
     * @return list<object>
     */
    public function getFetchJobs(Deployment $deployment): array
    {
        $step = $deployment->addSteps([
            [
                'name' => 'fetch-image',
                'status' => DeploymentStatus::PENDING,
                'progress_mode' => ProgressMode::DETERMINATE,
                'progress_total' => (int) $deployment->imageVersion->size,
            ],
        ])[0];

        return [new FetchImageJob($step)];
    }

    /**
     * Makes the guest from the image that {@see getFetchJobs()} put on the node.
     *
     * @param  array<string, string|null>  $provisionerFields  by field key
     * @param  ?string  $sshKeys  Newline-separated public keys, the shape cloud-init's `sshkeys` takes.
     * @param  list<string>  $nameservers  The guest's own, or none for its pool's or node's.
     * @return list<object>
     */
    public function getInstallJobs(
        Deployment $deployment,
        ?string $accountPassword,
        array $provisionerFields = [],
        ?string $sshKeys = null,
        array $nameservers = [],
    ): array {
        $jobs = $this->createInstallStepsAndJobs($deployment, $nameservers);

        return $this->appendOptionalJobs($deployment, $accountPassword, $sshKeys, $jobs, $provisionerFields);
    }

    /**
     * Its size, like the download's, comes out of the panel's own records.
     *
     * This used to open a connection to the node and read the template's config
     * just to size a progress bar. There is no template to read any more, and
     * the image version already knows both figures -- what has to be
     * transferred, and what the imported disk will occupy -- so a build no
     * longer needs the node to be reachable before it can be queued.
     *
     * @param  list<string>  $nameservers
     */
    private function createInstallStepsAndJobs(Deployment $deployment, array $nameservers): array
    {
        $steps = $deployment->addSteps([
            [
                'name' => 'import',
                'status' => DeploymentStatus::PENDING,
                'progress_mode' => ProgressMode::DETERMINATE,
                'progress_total' => $deployment->imageVersion->minimumDiskSize(),
            ],
            [
                'name' => 'configure',
                'status' => DeploymentStatus::PENDING,
                'progress_mode' => ProgressMode::INDETERMINATE,
            ],
        ]);

        return [
            new ImportVmJob($steps[0]),
            new ConfigureVmJob($steps[1], $nameservers),
        ];
    }

    /**
     * @param  array<string, string|null>  $provisionerFields  by field key
     */
    private function appendOptionalJobs(
        Deployment $deployment,
        ?string $accountPassword,
        ?string $sshKeys,
        array $jobs,
        array $provisionerFields,
    ): array {
        if (filled($accountPassword)) {
            $step = $deployment->addSteps([
                [
                    'name' => 'update-password',
                    'status' => DeploymentStatus::PENDING,
                    'progress_mode' => ProgressMode::INDETERMINATE,
                ],
            ])[0];
            $jobs[] = new UpdatePasswordJob($step, $accountPassword);
        }

        if (filled($sshKeys)) {
            $step = $deployment->addSteps([
                [
                    'name' => 'update-ssh-keys',
                    'status' => DeploymentStatus::PENDING,
                    'progress_mode' => ProgressMode::INDETERMINATE,
                ],
            ])[0];
            $jobs[] = new UpdateSshKeysJob($step, $sshKeys);
        }

        // After everything else that writes cloud-init, and before the first
        // boot: the scripts have to be on the node when Proxmox builds the
        // guest's cloud-init drive, which it does as the guest starts.
        if ($deployment->imageDefinition?->provisioners()->exists()) {
            $step = $deployment->addSteps([
                [
                    'name' => 'prepare-provisioners',
                    'status' => DeploymentStatus::PENDING,
                    'progress_mode' => ProgressMode::INDETERMINATE,
                ],
            ])[0];
            $jobs[] = new PrepareProvisionersJob($step, $provisionerFields);
        }

        if ($deployment->should_start_on_completion) {
            $step = $deployment->addSteps([
                [
                    'name' => 'start-vm',
                    'status' => DeploymentStatus::PENDING,
                    'progress_mode' => ProgressMode::INDETERMINATE,
                ],
            ])[0];
            $jobs[] = new SendPowerCommandJob($step, PowerCommand::START);

            // Not a step: it doesn't hold up the build, and cloudbase-init applies the same
            // settings anyway if the agent never answers.
            if (OsProfiles::isWindows($deployment->imageDefinition->ostype ?? '')) {
                $jobs[] = new PrepareWindowsGuestJob($deployment->server, filled($accountPassword) ? $accountPassword : null);
            }
        }

        return $jobs;
    }
}
