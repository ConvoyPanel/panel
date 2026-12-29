<?php

use App\Actions\Server\BuildServerAction;
use App\Data\Server\Proxmox\GuestAgent\GuestAgentExecStatusData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\PrepareWindowsGuestJob;
use App\Jobs\Server\SendPowerCommandJob;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Bus;

function buildJobsFor(Server $server, string $ostype, ?string $password, bool $start = true): array
{
    $definition = installableImage();
    $definition->update(['ostype' => $ostype]);

    $deployment = Deployment::create([
        'server_id' => $server->id,
        'image_definition_id' => $definition->id,
        'image_version_id' => $definition->latestVersion()->id,
        'type' => DeploymentType::INSTALL,
        'status' => DeploymentStatus::PENDING,
        'should_start_on_completion' => $start,
        'requested_at' => now(),
    ]);

    return app(BuildServerAction::class)->getJobs($deployment, $password);
}

/** Runs the job against a VM whose config digest is $digest, with $agent answering for the guest. */
function runApplyJob(PrepareWindowsGuestJob $job, string $digest, Closure $agent, ?string $setupInProgress = '0x0', array $vmConfig = []): void
{
    $config = Mockery::mock(ProxmoxConfigClient::class);
    $config->shouldReceive('setServer')->andReturnSelf();
    // As Proxmox returns it: the password masked.
    $config->shouldReceive('getRawConfig')->andReturn(['cipassword' => '**********', 'digest' => $digest, ...$vmConfig]);

    $network = Mockery::mock(ProxmoxNetworkClient::class);
    $network->shouldReceive('setNode')->andReturnSelf();
    $network->shouldReceive('getDnsServers')->andReturn(['192.0.2.53']);

    $client = Mockery::mock(ProxmoxGuestAgentClient::class);
    $client->shouldReceive('setServer')->andReturnSelf();

    // Null: a guest that refuses commands through the agent.
    if ($setupInProgress === null) {
        $client->shouldReceive('exec')->andThrow(new RequestException(
            new Response(new GuzzleResponse(500, [], json_encode(['message' => "Agent error: Command guest-exec has been disabled for this instance\n"]))),
        ));
    } else {
        $client->shouldReceive('exec')->with(['reg.exe', 'query', 'HKLM\\SYSTEM\\Setup', '/v', 'SystemSetupInProgress'])->andReturn(42);
        $client->shouldReceive('getExecStatus')->with(42)->andReturn(new GuestAgentExecStatusData(
            exited: true,
            exitCode: 0,
            outData: "\r\nHKEY_LOCAL_MACHINE\\SYSTEM\\Setup\r\n    SystemSetupInProgress    REG_DWORD    {$setupInProgress}\r\n\r\n",
            errData: null,
            outTruncated: false,
            errTruncated: false,
            signal: null,
        ));
    }

    $agent($client);

    $job->handle($config, $client, $network);
}

it('sets up a Windows build through the agent right after the VM starts', function (): void {
    [, , $server] = createServerModel();

    $jobs = buildJobsFor($server, 'win11', 'Corr3ct-Horse');
    $classes = array_map(fn ($job) => $job::class, $jobs);

    expect(array_slice($classes, -2))->toBe([SendPowerCommandJob::class, PrepareWindowsGuestJob::class])
        ->and(end($jobs)->password)->toBe('Corr3ct-Horse');
});

it('leaves the agent out when there is nothing for it to do', function (string $ostype, ?string $password, bool $start): void {
    [, , $server] = createServerModel();

    $classes = array_map(fn ($job) => $job::class, buildJobsFor($server, $ostype, $password, $start));

    expect($classes)->not->toContain(PrepareWindowsGuestJob::class);
})->with([
    'Linux' => ['l26', 'Corr3ct-Horse', true],
    'not started' => ['win11', 'Corr3ct-Horse', false],
]);

it('sets the password once the agent answers', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new PrepareWindowsGuestJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent): void {
        $agent->shouldReceive('setUserPassword')->once()->with('Administrator', 'Corr3ct-Horse');
    });

    Bus::assertNotDispatched(PrepareWindowsGuestJob::class);
});

it('waits for Windows setup to finish, which resets the password again', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new PrepareWindowsGuestJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent): void {
        $agent->shouldNotReceive('setUserPassword');
    }, setupInProgress: '0x1');

    Bus::assertDispatched(PrepareWindowsGuestJob::class);
});

it('sets the password on a guest that will not say whether setup is running', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new PrepareWindowsGuestJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent): void {
        $agent->shouldReceive('setUserPassword')->once()->with('Administrator', 'Corr3ct-Horse');
    }, setupInProgress: null);

    Bus::assertNotDispatched(PrepareWindowsGuestJob::class);
});

it('tries again while the agent is not up yet', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new PrepareWindowsGuestJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent): void {
        $agent->shouldReceive('setUserPassword')->andThrow(new GuestAgentUnavailableException('not running'));
    });

    Bus::assertDispatched(PrepareWindowsGuestJob::class, fn (PrepareWindowsGuestJob $job) => $job->deadline !== null
        && $job->digest === 'abc123'
        && $job->delay !== null);
});

it('stops trying once the window has passed', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new PrepareWindowsGuestJob($server, 'Corr3ct-Horse', now()->subSecond()->getTimestamp(), 'abc123'), 'abc123', function ($agent): void {
        $agent->shouldReceive('setUserPassword')->andThrow(new GuestAgentUnavailableException('not running'));
    });

    Bus::assertNotDispatched(PrepareWindowsGuestJob::class);
});

it('keeps trying while Proxmox is still starting the VM', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new PrepareWindowsGuestJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent): void {
        $agent->shouldReceive('setUserPassword')->andThrow(new GuestAgentUnavailableException('stopped', isServerStopped: true));
    });

    Bus::assertDispatched(PrepareWindowsGuestJob::class);
});

it('does not set a password that has been changed since', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    // The digest the first attempt saw is not the VM's any more.
    runApplyJob(new PrepareWindowsGuestJob($server, 'Corr3ct-Horse', now()->addMinute()->getTimestamp(), 'abc123'), 'def456', function ($agent): void {
        $agent->shouldNotReceive('setUserPassword');
    });

    Bus::assertNotDispatched(PrepareWindowsGuestJob::class);
});

it('prepares a Windows build without a password too, for its network', function (): void {
    [, , $server] = createServerModel();

    $jobs = buildJobsFor($server, 'win11', null);

    expect(end($jobs))->toBeInstanceOf(PrepareWindowsGuestJob::class)
        ->and(end($jobs)->password)->toBeNull();
});

it('gives the guest its static address once setup is done', function (): void {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new PrepareWindowsGuestJob($server, null), 'abc123', function ($agent): void {
        $agent->shouldNotReceive('setUserPassword');
        $agent->shouldReceive('exec')
            ->with(Mockery::on(fn (array $command) => $command[0] === 'powershell.exe'
                && $command[3] === '-EncodedCommand'
                && str_contains(mb_convert_encoding(base64_decode($command[4]), 'UTF-8', 'UTF-16LE'), "-IPAddress '10.10.0.2' -PrefixLength 24 -DefaultGateway '10.10.0.1'")))
            ->once()
            ->andReturn(43);
        $agent->shouldReceive('getExecStatus')->with(43)->andReturn(new GuestAgentExecStatusData(
            exited: true, exitCode: 0, outData: '', errData: null, outTruncated: false, errTruncated: false, signal: null,
        ));
    }, vmConfig: [
        'net0' => 'virtio=BC:24:11:A6:88:96,bridge=nat1,firewall=1',
        'ipconfig0' => 'ip=10.10.0.2/24,gw=10.10.0.1',
    ]);

    Bus::assertNotDispatched(PrepareWindowsGuestJob::class);
});
