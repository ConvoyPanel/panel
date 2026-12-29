<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\CompleteDeploymentJob;
use App\Models\Deployment;
use App\Notifications\ServerReady;
use App\Settings\AccountSettings;
use App\Settings\MailSettings;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $mail = app(MailSettings::class);
    $mail->host = 'smtp.example.com';
    $mail->save();

    [$this->owner, , $this->server] = createServerModel();
});

/** The last job of a new server's build. */
function completeDeployment(Deployment $deployment): void
{
    app()->call([new CompleteDeploymentJob($deployment, notifiesOwner: true), 'handle']);
}

function deploymentOf(DeploymentType $type): Deployment
{
    return Deployment::create([
        'server_id' => test()->server->id,
        'type' => $type,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
}

it('emails the owner when a new server finishes installing', function (): void {
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALLING]);

    completeDeployment(deploymentOf(DeploymentType::INSTALL));

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);

    Notification::assertSentTo($this->owner, ServerReady::class);
});

it('stays quiet for a reinstall or a migration', function (DeploymentType $type): void {
    // Both are things that happen to a server the owner already has.
    completeDeployment(deploymentOf($type));

    Notification::assertNothingSent();
})->with([
    'reinstall' => DeploymentType::REINSTALL,
    'migration' => DeploymentType::MIGRATE,
]);

it('stays quiet when the owner chose the operating system themselves', function (): void {
    app()->call([new CompleteDeploymentJob(deploymentOf(DeploymentType::INSTALL)), 'handle']);

    Notification::assertNothingSent();
});

it('emails once when the last job runs twice', function (): void {
    $deployment = deploymentOf(DeploymentType::INSTALL);

    completeDeployment($deployment);
    completeDeployment($deployment->fresh());

    Notification::assertSentTimes(ServerReady::class, 1);
});

it('stays quiet when an admin has turned it off', function (): void {
    $settings = app(AccountSettings::class);
    $settings->send_server_ready_email = false;
    $settings->save();

    completeDeployment(deploymentOf(DeploymentType::INSTALL));

    Notification::assertNothingSent();
});

it('stays quiet when the panel has no mail relay', function (): void {
    $mail = app(MailSettings::class);
    $mail->host = '';
    $mail->save();
    config()->set('mail.default', 'array');

    completeDeployment(deploymentOf(DeploymentType::INSTALL));

    Notification::assertNothingSent();
});

it('sends nothing to subusers', function (): void {
    $subuser = subuser($this->server, []);

    completeDeployment(deploymentOf(DeploymentType::INSTALL));

    Notification::assertNotSentTo($subuser, ServerReady::class);
    Notification::assertSentTimes(ServerReady::class, 1);
});
