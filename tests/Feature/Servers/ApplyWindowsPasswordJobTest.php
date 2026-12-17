<?php

use App\Actions\Server\BuildServerAction;
use App\Data\Server\Proxmox\GuestAgent\GuestAgentExecStatusData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\ApplyWindowsPasswordJob;
use App\Jobs\Server\SendPowerCommandJob;
use App\Models\Deployment;
use App\Models\Server;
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
function runApplyJob(ApplyWindowsPasswordJob $job, string $digest, Closure $agent, ?string $setupInProgress = '0x0'): void
{
    $config = Mockery::mock(ProxmoxConfigClient::class);
    $config->shouldReceive('setServer')->andReturnSelf();
    // As Proxmox returns it: the password masked.
    $config->shouldReceive('getRawConfig')->andReturn(['cipassword' => '**********', 'digest' => $digest]);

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

    $job->handle($config, $client);
}

it('sets a Windows build\'s password through the agent right after the VM starts', function () {
    [, , $server] = createServerModel();

    $jobs = buildJobsFor($server, 'win11', 'Corr3ct-Horse');
    $classes = array_map(fn ($job) => $job::class, $jobs);

    expect(array_slice($classes, -2))->toBe([SendPowerCommandJob::class, ApplyWindowsPasswordJob::class])
        ->and(end($jobs)->password)->toBe('Corr3ct-Horse');
});

it('leaves the agent out when there is nothing for it to do', function (string $ostype, ?string $password, bool $start) {
    [, , $server] = createServerModel();

    $classes = array_map(fn ($job) => $job::class, buildJobsFor($server, $ostype, $password, $start));

    expect($classes)->not->toContain(ApplyWindowsPasswordJob::class);
})->with([
    'Linux' => ['l26', 'Corr3ct-Horse', true],
    'no password' => ['win11', null, true],
    'not started' => ['win11', 'Corr3ct-Horse', false],
]);

it('sets the password once the agent answers', function () {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new ApplyWindowsPasswordJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent) {
        $agent->shouldReceive('setUserPassword')->once()->with('Administrator', 'Corr3ct-Horse');
    });

    Bus::assertNotDispatched(ApplyWindowsPasswordJob::class);
});

it('waits for Windows setup to finish, which resets the password again', function () {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new ApplyWindowsPasswordJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent) {
        $agent->shouldNotReceive('setUserPassword');
    }, setupInProgress: '0x1');

    Bus::assertDispatched(ApplyWindowsPasswordJob::class);
});

it('sets the password on a guest that will not say whether setup is running', function () {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new ApplyWindowsPasswordJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent) {
        $agent->shouldReceive('setUserPassword')->once()->with('Administrator', 'Corr3ct-Horse');
    }, setupInProgress: null);

    Bus::assertNotDispatched(ApplyWindowsPasswordJob::class);
});

it('tries again while the agent is not up yet', function () {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new ApplyWindowsPasswordJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent) {
        $agent->shouldReceive('setUserPassword')->andThrow(new GuestAgentUnavailableException('not running'));
    });

    Bus::assertDispatched(ApplyWindowsPasswordJob::class, fn (ApplyWindowsPasswordJob $job) => $job->deadline !== null
        && $job->digest === 'abc123'
        && $job->delay !== null);
});

it('stops trying once the window has passed', function () {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new ApplyWindowsPasswordJob($server, 'Corr3ct-Horse', now()->subSecond()->getTimestamp(), 'abc123'), 'abc123', function ($agent) {
        $agent->shouldReceive('setUserPassword')->andThrow(new GuestAgentUnavailableException('not running'));
    });

    Bus::assertNotDispatched(ApplyWindowsPasswordJob::class);
});

it('keeps trying while Proxmox is still starting the VM', function () {
    Bus::fake();
    [, , $server] = createServerModel();

    runApplyJob(new ApplyWindowsPasswordJob($server, 'Corr3ct-Horse'), 'abc123', function ($agent) {
        $agent->shouldReceive('setUserPassword')->andThrow(new GuestAgentUnavailableException('stopped', isServerStopped: true));
    });

    Bus::assertDispatched(ApplyWindowsPasswordJob::class);
});

it('does not set a password that has been changed since', function () {
    Bus::fake();
    [, , $server] = createServerModel();

    // The digest the first attempt saw is not the VM's any more.
    runApplyJob(new ApplyWindowsPasswordJob($server, 'Corr3ct-Horse', now()->addMinute()->getTimestamp(), 'abc123'), 'def456', function ($agent) {
        $agent->shouldNotReceive('setUserPassword');
    });

    Bus::assertNotDispatched(ApplyWindowsPasswordJob::class);
});
